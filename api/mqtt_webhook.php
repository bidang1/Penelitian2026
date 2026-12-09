<?php
// EMQX Cloud Data Integration Webhook processor for RFID MQTT taps and RTT telemetry

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/mqtt_helper.php';

/**
 * Constant-time verification of the EMQX X-Webhook-Secret header.
 * Never allows an unconfigured (empty) expected secret.
 */
function verifyWebhookSecret(?string $provided, string $expected): bool
{
    if ($expected === '' || $provided === null || $provided === '') {
        return false;
    }

    return hash_equals($expected, $provided);
}

/**
 * Parse raw HTTP POST body from EMQX Cloud Webhook (either Rule Engine envelope or direct JSON).
 *
 * @throws InvalidArgumentException on empty, malformed, or non-object JSON payload.
 */
function parseWebhookEnvelope(string $rawBody): array
{
    $trimmed = trim($rawBody);
    if ($trimmed === '' || $trimmed[0] !== '{') {
        throw new InvalidArgumentException('Request body must be a non-empty JSON object');
    }

    $decoded = json_decode($trimmed, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        throw new InvalidArgumentException('Malformed JSON body');
    }

    $prefix = defined('MQTT_TOPIC_PREFIX') ? rtrim((string)MQTT_TOPIC_PREFIX, '/') : 'himatif/presensi';

    if (array_key_exists('payload', $decoded)) {
        $rawPayload = $decoded['payload'];

        if (is_string($rawPayload)) {
            $payloadBytes = strlen($rawPayload);
            $innerTrimmed = trim($rawPayload);
            if ($innerTrimmed === '' || $innerTrimmed[0] !== '{') {
                throw new InvalidArgumentException('MQTT payload string must be a JSON object');
            }
            $payload = json_decode($innerTrimmed, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
                throw new InvalidArgumentException('Malformed MQTT payload JSON');
            }
        } elseif (is_array($rawPayload)) {
            if (!empty($rawPayload) && array_is_list($rawPayload)) {
                throw new InvalidArgumentException('MQTT payload must be a JSON object');
            }
            $payload = $rawPayload;
            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $payloadBytes = strlen($encoded !== false ? $encoded : '{}');
        } else {
            throw new InvalidArgumentException('MQTT payload must be a JSON string or object');
        }

        $topic = isset($decoded['topic']) && is_string($decoded['topic']) ? trim($decoded['topic']) : '';
        if ($topic === '') {
            $topic = (isset($payload['rtt_ms']) && !isset($payload['uid']))
                ? $prefix . '/metrics/rtt'
                : $prefix . '/tap';
        }
    } else {
        $payload = $decoded;
        $payloadBytes = strlen($rawBody);
        $topic = (isset($payload['rtt_ms']) && !isset($payload['uid']))
            ? $prefix . '/metrics/rtt'
            : $prefix . '/tap';
    }

    return [
        'topic'         => $topic,
        'payload'       => $payload,
        'payload_bytes' => $payloadBytes,
    ];
}

/**
 * Process an incoming RFID tap from ESP8266 over MQTT, persist attendance/metrics,
 * and publish device response + live dashboard events.
 */
function processMqttTap(PDO $db, array $payload, int $payloadBytes, callable $publisher): array
{
    $start = microtime(true);

    $rawDeviceId = (string)($payload['device_id'] ?? '');
    $deviceId = preg_replace('/[^a-zA-Z0-9_-]/', '', $rawDeviceId);
    if ($deviceId === null || $deviceId === '') {
        $deviceId = 'esp8266-1';
    }

    $uid   = strtoupper(trim((string)($payload['uid'] ?? '')));
    if ($uid === '') {
        return [
            'success' => false,
            'status'  => 'invalid',
            'message' => 'UID kosong',
        ];
    }

    $reqId = (int)($payload['req_id'] ?? 0);
    $heap  = (isset($payload['heap']) && $payload['heap'] !== '' && is_numeric($payload['heap'])) ? (int)$payload['heap'] : null;
    $rssi  = (isset($payload['rssi']) && $payload['rssi'] !== '' && is_numeric($payload['rssi'])) ? (int)$payload['rssi'] : null;
    $qos   = max(0, min(2, (int)($payload['qos'] ?? 1)));

    $today       = date('Y-m-d');
    $nowDateTime = date('Y-m-d H:i:s');
    $currentTime = date('H:i:s');
    $waktu       = date('H:i');

    $prefix = defined('MQTT_TOPIC_PREFIX') ? rtrim((string)MQTT_TOPIC_PREFIX, '/') : 'himatif/presensi';

    // Server active_session is the Single Source of Truth
    $session       = getActiveSessionState($db);
    $sessionId     = (string)$session['id'];
    $sessionName   = (string)$session['name'];
    $sessionStatus = (string)$session['status'];

    // Resolve active event (same fallback order as api/check_uid.php)
    $activeEvent = $db->query("SELECT id, name, start_time, end_time, target_audience FROM events WHERE is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$activeEvent) {
        $activeEvent = $db->query("SELECT id, name, start_time, end_time, target_audience FROM events ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    }
    $eventId        = $activeEvent ? (int)$activeEvent['id'] : 1;
    $eventName      = $activeEvent ? (string)$activeEvent['name'] : 'Kegiatan HIMA Umum';
    $startTime      = ($activeEvent && !empty($activeEvent['start_time'])) ? (string)$activeEvent['start_time'] : '08:00:00';
    $targetAudience = ($activeEvent && !empty($activeEvent['target_audience'])) ? (string)$activeEvent['target_audience'] : 'all';

    $finalize = function (
        string $status,
        string $name,
        string $nim,
        string $role,
        bool $telat,
        string $message
    ) use (
        $db,
        $publisher,
        $start,
        $prefix,
        $deviceId,
        $reqId,
        $uid,
        $sessionId,
        $sessionName,
        $eventName,
        $waktu,
        $today,
        $payloadBytes,
        $qos,
        $heap,
        $rssi
    ): array {
        $serverProcessMs = round((microtime(true) - $start) * 1000, 2);

        // Insert metric row before publishing response so ESP8266 RTT telemetry always finds it
        $metricId = 0;
        try {
            $stmtMetric = $db->prepare('
                INSERT INTO mqtt_metrics (
                    req_id, device_id, uid, tap_status, qos, payload_bytes,
                    server_process_ms, emqx_publish_ms, esp_free_heap, esp_rssi
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $stmtMetric->execute([
                $reqId,
                $deviceId,
                $uid,
                $status,
                $qos,
                $payloadBytes,
                $serverProcessMs,
                0.0,
                $heap,
                $rssi,
            ]);
            $metricId = (int)$db->lastInsertId();
        } catch (\Throwable $e) {
            error_log('mqtt_metrics insert failed: ' . $e->getMessage());
        }

        $responsePayload = [
            'req_id'     => $reqId,
            'status'     => $status,
            'uid'        => $uid,
            'name'       => $name,
            'nim'        => $nim,
            'role'       => $role,
            'session_id' => $sessionId,
            'session'    => $sessionName,
            'event_name' => $eventName,
            'telat'      => $telat,
            'waktu'      => $waktu,
            'server_ms'  => $serverProcessMs,
            'message'    => $message,
        ];

        $pubResp = $publisher($prefix . '/response/' . $deviceId, $responsePayload, 1, false);
        $emqxPublishMs = is_array($pubResp) ? (float)($pubResp['publish_ms'] ?? 0.0) : 0.0;

        if ($metricId > 0) {
            try {
                $stmtUpdatePub = $db->prepare('UPDATE mqtt_metrics SET emqx_publish_ms = ? WHERE id = ?');
                $stmtUpdatePub->execute([$emqxPublishMs, $metricId]);
            } catch (\Throwable $e) {
                error_log('mqtt_metrics publish_ms update failed: ' . $e->getMessage());
            }
        }

        $livePayload = [
            'type'       => 'tap',
            'req_id'     => $reqId,
            'device_id'  => $deviceId,
            'status'     => $status,
            'uid'        => $uid,
            'name'       => $name,
            'nim'        => $nim,
            'role'       => $role,
            'session_id' => $sessionId,
            'session'    => $sessionName,
            'event_name' => $eventName,
            'telat'      => $telat,
            'waktu'      => $waktu,
            'date'       => $today,
            'message'    => $message,
            'metrics'    => [
                'payload_bytes' => $payloadBytes,
                'server_ms'     => $serverProcessMs,
                'publish_ms'    => $emqxPublishMs,
                'qos'           => $qos,
                'heap'          => $heap,
                'rssi'          => $rssi,
            ],
        ];

        $pubLive = $publisher($prefix . '/live', $livePayload, 1, false);

        return [
            'success'           => true,
            'status'            => $status,
            'req_id'            => $reqId,
            'device_id'         => $deviceId,
            'uid'               => $uid,
            'name'              => $name,
            'nim'               => $nim,
            'role'              => $role,
            'session_id'        => $sessionId,
            'session'           => $sessionName,
            'event_name'        => $eventName,
            'telat'             => $telat,
            'waktu'             => $waktu,
            'date'              => $today,
            'message'           => $message,
            'server_process_ms' => $serverProcessMs,
            'emqx_publish_ms'   => $emqxPublishMs,
            'response_pub'      => $pubResp,
            'live_pub'          => $pubLive,
        ];
    };

    // 1. Lookup active student by UID
    $stmtStudent = $db->prepare('SELECT id, name, nim, category, division, position FROM students WHERE uid = ? AND is_active = 1 LIMIT 1');
    $stmtStudent->execute([$uid]);
    $student = $stmtStudent->fetch(PDO::FETCH_ASSOC);

    if (!$student) {
        if ($uid !== '') {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $sqlUpsert = '
                    INSERT INTO unknown_cards (uid, first_seen, last_seen, tap_count)
                    VALUES (?, ?, ?, 1)
                    ON CONFLICT(uid) DO UPDATE SET
                        tap_count = tap_count + 1,
                        last_seen = CURRENT_TIMESTAMP
                ';
            } else {
                $sqlUpsert = '
                    INSERT INTO unknown_cards (uid, first_seen, last_seen, tap_count)
                    VALUES (?, ?, ?, 1)
                    ON DUPLICATE KEY UPDATE
                        tap_count = tap_count + 1,
                        last_seen = CURRENT_TIMESTAMP
                ';
            }
            $db->prepare($sqlUpsert)->execute([$uid, $nowDateTime, $nowDateTime]);
        }

        return $finalize('unknown', '', '', '', false, 'Kartu belum terdaftar');
    }

    // 2. Target audience & committee validation (mirrors api/check_uid.php)
    $isCommittee   = false;
    $committeeRole = '';

    if ($eventId > 0) {
        try {
            $stmtComm = $db->prepare('SELECT role, division FROM event_committees WHERE event_id = ? AND student_id = ? LIMIT 1');
            $stmtComm->execute([$eventId, $student['id']]);
            $commRow = $stmtComm->fetch(PDO::FETCH_ASSOC);
            if ($commRow) {
                $isCommittee   = true;
                $committeeRole = (string)$commRow['role'];
            }
        } catch (\Throwable $e) {
        }
    }

    if (!$isCommittee) {
        try {
            $stmtCommAny = $db->prepare('SELECT role, division FROM event_committees WHERE student_id = ? LIMIT 1');
            $stmtCommAny->execute([$student['id']]);
            $commAny = $stmtCommAny->fetch(PDO::FETCH_ASSOC);
            if ($commAny) {
                $isCommittee   = true;
                $committeeRole = (string)$commAny['role'];
            }
        } catch (\Throwable $e) {
        }
    }

    if (!$isCommittee && !empty($student['position'])) {
        $posLower = strtolower((string)$student['position']);
        $keywords = ['panitia', 'ketua', 'sie', 'koor', 'sekretaris', 'bendahara', 'pengurus', 'divisi', 'bidang'];
        foreach ($keywords as $kw) {
            if (strpos($posLower, $kw) !== false) {
                $isCommittee   = true;
                $committeeRole = (string)$student['position'];
                break;
            }
        }
    }

    $studentName = (string)$student['name'];
    $studentNim  = (string)($student['nim'] ?? '');
    $role        = $committeeRole !== ''
        ? $committeeRole
        : (!empty($student['position']) ? (string)$student['position'] : (string)($student['category'] ?? ''));

    $isAllowed = false;
    $rejectMsg = '';

    if ($targetAudience === 'all') {
        $isAllowed = true;
    } elseif ($targetAudience === 'bpi_bph') {
        $cat = strtoupper(trim((string)($student['category'] ?? '')));
        if (in_array($cat, ['BPI', 'BPH'], true) || $isCommittee) {
            $isAllowed = true;
        } else {
            $rejectMsg = 'Akses Ditolak: Acara ini khusus untuk pengurus BPI & BPH.';
        }
    } else {
        if ($isCommittee) {
            $isAllowed = true;
        } else {
            $rejectMsg = 'Akses Ditolak: Hanya mahasiswa yang terdaftar sebagai panitia yang dapat melakukan presensi.';
        }
    }

    if (!$isAllowed) {
        return $finalize('not_allowed', $studentName, $studentNim, $role, false, $rejectMsg);
    }

    // 3. Check duplicate attendance for (student_id, event_id, tap_date, session_id)
    $stmtAttend = $db->prepare('SELECT id, telat FROM attendance WHERE student_id = ? AND event_id = ? AND tap_date = ? AND session_id = ? LIMIT 1');
    $stmtAttend->execute([$student['id'], $eventId, $today, $sessionId]);
    $existing = $stmtAttend->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        return $finalize(
            'already_attended',
            $studentName,
            $studentNim,
            $role,
            (bool)($existing['telat'] ?? false),
            'Sudah absen pada ' . $sessionName
        );
    }

    // 4. Determine lateness: nonaktif session OR sesi_1 past event start_time
    $isTelat = ($sessionStatus === 'nonaktif' || ($sessionId === 'sesi_1' && $currentTime > $startTime)) ? 1 : 0;

    // 5. Insert attendance with QoS 1 duplicate redelivery race protection
    try {
        $stmtInsert = $db->prepare('
            INSERT INTO attendance (student_id, event_id, session_id, session_name, uid, tap_time, tap_date, telat)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmtInsert->execute([
            $student['id'],
            $eventId,
            $sessionId,
            $sessionName,
            $uid,
            $nowDateTime,
            $today,
            $isTelat,
        ]);
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        if ((string)$e->getCode() === '23000'
            || stripos($msg, 'Duplicate entry') !== false
            || stripos($msg, 'UNIQUE constraint failed') !== false
        ) {
            return $finalize(
                'already_attended',
                $studentName,
                $studentNim,
                $role,
                false,
                'Sudah absen pada ' . $sessionName
            );
        }
        throw $e;
    }

    $registeredMsg = $isCommittee
        ? 'Selamat datang Panitia: ' . $studentName . ($committeeRole !== '' ? " ({$committeeRole})" : '')
        : 'Presensi berhasil: ' . $studentName;

    return $finalize('registered', $studentName, $studentNim, $role, (bool)$isTelat, $registeredMsg);
}

/**
 * Update the most recent matching mqtt_metrics row with ESP8266 round-trip time telemetry.
 */
function processMqttRtt(PDO $db, array $payload): bool
{
    $reqId = isset($payload['req_id']) && is_numeric($payload['req_id']) ? (int)$payload['req_id'] : 0;
    $deviceId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($payload['device_id'] ?? ''));

    if ($reqId <= 0 || $deviceId === null || $deviceId === '') {
        return false;
    }

    if (!isset($payload['rtt_ms']) || !is_numeric($payload['rtt_ms'])) {
        return false;
    }
    $rttMs = (int)$payload['rtt_ms'];
    if ($rttMs < 0) {
        return false;
    }

    $heap = (isset($payload['heap']) && is_numeric($payload['heap']) && (int)$payload['heap'] > 0)
        ? (int)$payload['heap']
        : null;

    // Select latest row ID first so update works identically on MySQL and SQLite
    $stmtFind = $db->prepare('SELECT id FROM mqtt_metrics WHERE device_id = ? AND req_id = ? ORDER BY id DESC LIMIT 1');
    $stmtFind->execute([$deviceId, $reqId]);
    $row = $stmtFind->fetch(PDO::FETCH_ASSOC);

    if (!$row || !isset($row['id'])) {
        return false;
    }

    if ($heap !== null) {
        $stmtUpd = $db->prepare('UPDATE mqtt_metrics SET esp_rtt_ms = ?, esp_free_heap = ? WHERE id = ?');
        $stmtUpd->execute([$rttMs, $heap, (int)$row['id']]);
    } else {
        $stmtUpd = $db->prepare('UPDATE mqtt_metrics SET esp_rtt_ms = ? WHERE id = ?');
        $stmtUpd->execute([$rttMs, (int)$row['id']]);
    }

    return $stmtUpd->rowCount() > 0;
}

/**
 * Route an inbound EMQX webhook topic using an explicit allowlist.
 * Non-allowlisted topics are ignored without touching DB or publishing.
 */
function routeWebhookMessage(PDO $db, string $topic, array $payload, int $payloadBytes, callable $publisher): array
{
    $prefix = defined('MQTT_TOPIC_PREFIX') ? rtrim((string)MQTT_TOPIC_PREFIX, '/') : 'himatif/presensi';

    if ($topic === $prefix . '/metrics/rtt') {
        $updated = processMqttRtt($db, $payload);
        return [
            'success' => true,
            'type'    => 'rtt',
            'updated' => $updated,
        ];
    }

    if ($topic === $prefix . '/tap') {
        return processMqttTap($db, $payload, $payloadBytes, $publisher);
    }

    return [
        'success' => true,
        'ignored' => true,
        'topic'   => $topic,
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (PHP_SAPI !== 'cli') {
        header('Content-Type: application/json; charset=UTF-8');
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'POST') {
        sendJSON(['success' => false, 'message' => 'Method not allowed'], 405);
    }

    // Verify shared secret strictly BEFORE touching DB or publishing to EMQX
    $providedSecret = $_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? null;
    if ($providedSecret === null && function_exists('getallheaders')) {
        foreach (getallheaders() as $headerName => $headerVal) {
            if (strcasecmp((string)$headerName, 'X-Webhook-Secret') === 0) {
                $providedSecret = (string)$headerVal;
                break;
            }
        }
    }
    $expectedSecret = defined('EMQX_WEBHOOK_SECRET') ? (string)EMQX_WEBHOOK_SECRET : '';
    if (!verifyWebhookSecret($providedSecret, $expectedSecret)) {
        sendJSON(['success' => false, 'message' => 'Unauthorized: Invalid webhook secret'], 401);
    }

    $rawBody = file_get_contents('php://input');
    try {
        $envelope = parseWebhookEnvelope($rawBody !== false ? $rawBody : '');
    } catch (InvalidArgumentException $e) {
        sendJSON(['success' => false, 'message' => $e->getMessage()], 400);
    }

    try {
        $topic = $envelope['topic'];
        $prefix = defined('MQTT_TOPIC_PREFIX') ? rtrim((string)MQTT_TOPIC_PREFIX, '/') : 'himatif/presensi';

        if ($topic !== $prefix . '/metrics/rtt' && $topic !== $prefix . '/tap') {
            sendJSON([
                'success' => true,
                'ignored' => true,
                'topic'   => $topic,
            ]);
        }

        $db = getDB();
        $publisher = static function (string $t, array|string $p, int $q = 1, bool $r = false): array {
            return emqxPublish($t, $p, $q, $r);
        };

        $result = routeWebhookMessage($db, $topic, $envelope['payload'], $envelope['payload_bytes'], $publisher);
        sendJSON($result);
    } catch (\Throwable $e) {
        error_log('MQTT webhook error: ' . $e->getMessage());
        sendJSON(['success' => false, 'message' => 'Internal server error processing MQTT webhook'], 500);
    }
}
