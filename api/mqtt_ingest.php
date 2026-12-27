<?php
// API ingest transaksi MQTT dari Python MQTT Subscriber Connector (EMQX Public Broker)
// Menerapkan:
//   - Idempotensi ketat berbasis transaction_id unik (UNIQUE constraint di MySQL)
//   - Pemisahan duplikasi pesan MQTT (retransmission QoS 1 -> duplicate_flag=1) vs duplikasi DB (database_record_count)
//   - Pencatatan timestamp t0 (tap ESP32), t1 (publish), t2 (subscriber receive), t3 (database commit)
//   - Validasi bisnis setara dengan api/check_uid.php (Sistem A)

require_once __DIR__ . '/../config.php';

/**
 * Validasi & normalisasi timestamp epoch ms (return null jika tidak valid / 0).
 */
function parseEpochMs($val): ?int
{
    if ($val === null || $val === '') {
        return null;
    }
    if (!is_numeric($val)) {
        return null;
    }
    $num = (int)$val;
    if ($num <= 0) {
        return null;
    }
    // Jika masih dalam detik (10 digit), konversi ke milidetik
    if ($num < 100000000000) {
        $num *= 1000;
    }
    // Rentang wajar 2020-01-01 s.d. 2050-01-01
    if ($num < 1577836800000 || $num > 2524608000000) {
        return null;
    }
    return $num;
}

/**
 * Hitung database_record_count aktual di tabel attendance untuk transaction_id tertentu.
 */
function countAttendanceByTxId(PDO $db, string $txId): int
{
    try {
        $stmt = $db->prepare("SELECT COUNT(*) FROM attendance WHERE transaction_id = ?");
        $stmt->execute([$txId]);
        return (int)$stmt->fetchColumn();
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * Proses transaksi tap kartu NFC dari MQTT secara idempoten.
 */
function processMqttTap(PDO $db, array $payload): array
{
    $procStart = microtime(true);

    $uid = strtoupper(trim((string)($payload['card_uid'] ?? $payload['uid'] ?? '')));
    if ($uid === '') {
        return [
            'http_code' => 400,
            'response'  => [
                'success' => false,
                'status'  => 'error',
                'message' => 'card_uid / uid tidak boleh kosong',
            ],
        ];
    }

    $deviceId = preg_replace('/[^A-Za-z0-9._-]/', '', trim((string)($payload['device_id'] ?? 'esp32-1')));
    if ($deviceId === '') {
        $deviceId = 'esp32-1';
    }

    $txId = preg_replace('/[^A-Za-z0-9._-]/', '', trim((string)($payload['transaction_id'] ?? '')));
    if ($txId === '') {
        // Fallback jika klien uji lupa menyertakan transaction_id (sebaiknya selalu dibuat di ESP32)
        $txId = 'TX-' . $deviceId . '-' . nowEpochMs() . '-' . bin2hex(random_bytes(3));
    }
    $txId = substr($txId, 0, 64);

    $systemType = trim((string)($payload['system_type'] ?? (defined('MQTT_SYSTEM_TYPE') ? MQTT_SYSTEM_TYPE : 'mqtt_emqx')));
    if ($systemType === '') {
        $systemType = 'mqtt_emqx';
    }
    $systemType = substr($systemType, 0, 32);

    $testId = trim((string)($payload['test_id'] ?? ''));
    if ($testId === '') {
        $testId = getActiveTestId($db);
    }
    $testId = substr(preg_replace('/[^A-Za-z0-9._-]/', '-', $testId), 0, 64);

    $t0 = parseEpochMs($payload['timestamp_tap'] ?? $payload['t0'] ?? null);
    $t1 = parseEpochMs($payload['timestamp_publish_or_request'] ?? $payload['t1'] ?? null);
    $t2 = parseEpochMs($payload['timestamp_broker_or_service_receive'] ?? $payload['t2'] ?? null) ?? nowEpochMs();

    $qos = isset($payload['qos']) ? max(0, min(2, (int)$payload['qos'])) : (defined('MQTT_QOS') ? (int)MQTT_QOS : 1);
    $payloadBytes = max(0, (int)($payload['payload_bytes'] ?? 0));
    $networkBytes = max($payloadBytes, (int)($payload['network_bytes'] ?? $payloadBytes));
    $espFreeHeap  = isset($payload['free_heap']) && is_numeric($payload['free_heap']) ? (int)$payload['free_heap'] : null;
    $espRssi      = isset($payload['rssi']) && is_numeric($payload['rssi']) ? (int)$payload['rssi'] : null;

    // ------------------------------------------------------------
    // 0. CEK IDEMPOTENSI (QoS 1 Retransmission Guard)
    //    Jika transaction_id sudah pernah diproses, JANGAN insert ulang!
    // ------------------------------------------------------------
    $stmtExisting = $db->prepare("SELECT * FROM mqtt_experiment_logs WHERE transaction_id = ? LIMIT 1");
    $stmtExisting->execute([$txId]);
    $existingLog = $stmtExisting->fetch();

    if ($existingLog) {
        $newRetransmit = ((int)$existingLog['retransmit_count']) + 1;
        $txRecordCount = countAttendanceByTxId($db, $txId);
        // Untuk transaksi already_attended, record asli milik transaksi sebelumnya sehingga
        // txId ini tidak boleh membuat record tambahan (0 tambahan -> total sesi tetap 1).
        if ($existingLog['transaction_status'] === 'already_attended') {
            $actualDbCount = $txRecordCount === 0 ? 1 : (1 + $txRecordCount);
        } else {
            $actualDbCount = $txRecordCount;
        }

        $existingNotes = trim((string)($existingLog['notes_or_error_code'] ?? ''));
        $dupNote = "retransmit={$newRetransmit}";
        if (strpos($existingNotes, 'retransmit=') !== false) {
            $updatedNotes = preg_replace('/retransmit=\d+/', $dupNote, $existingNotes);
        } else {
            $updatedNotes = $existingNotes !== '' ? ($existingNotes . ';' . $dupNote) : $dupNote;
        }
        $updatedNotes = substr((string)$updatedNotes, 0, 255);

        $stmtUpdDup = $db->prepare("
            UPDATE mqtt_experiment_logs
            SET duplicate_flag = 1,
                retransmit_count = ?,
                database_record_count = ?,
                network_bytes = network_bytes + ?,
                notes_or_error_code = ?
            WHERE id = ?
        ");
        $stmtUpdDup->execute([$newRetransmit, $actualDbCount, $networkBytes, $updatedNotes, $existingLog['id']]);

        // Ambil info mahasiswa, presensi, & acara untuk balasan yang konsisten ke ESP32
        $stmtStu = $db->prepare("SELECT name, nim FROM students WHERE uid = ? LIMIT 1");
        $stmtStu->execute([$uid]);
        $stuRow = $stmtStu->fetch();

        $attTelat = 0;
        $attSessionId = null;
        $attSessionName = null;
        $attEventName = '';
        try {
            $stmtAtt = $db->prepare("
                SELECT a.telat, a.session_id, a.session_name, e.name AS event_name
                FROM attendance a
                LEFT JOIN events e ON e.id = a.event_id
                WHERE a.transaction_id = ?
                LIMIT 1
            ");
            $stmtAtt->execute([$txId]);
            $attRow = $stmtAtt->fetch();
            if ($attRow) {
                $attTelat = (int)($attRow['telat'] ?? 0);
                $attSessionId = $attRow['session_id'] ?? null;
                $attSessionName = $attRow['session_name'] ?? null;
                $attEventName = $attRow['event_name'] ?? '';
            }
        } catch (\Throwable $e) {}

        $activeSession = getActiveSessionState($db);

        return [
            'http_code' => 200,
            'response'  => [
                'success'                             => true,
                'idempotent_replay'                   => true,
                'duplicate_flag'                      => 1,
                'retransmit_count'                    => $newRetransmit,
                'database_record_count'               => $actualDbCount,
                'transaction_id'                      => $txId,
                'test_id'                             => $existingLog['test_id'],
                'system_type'                         => $existingLog['system_type'],
                'device_id'                           => $deviceId,
                'uid'                                 => $uid,
                'card_uid'                            => $uid,
                'name'                                => $stuRow['name'] ?? '',
                'nim'                                 => $stuRow['nim'] ?? '',
                'status'                              => $existingLog['transaction_status'],
                'telat'                               => $attTelat,
                'session_id'                          => $attSessionId ?: $activeSession['id'],
                'session'                             => $attSessionName ?: $activeSession['name'],
                'event_name'                          => $attEventName,
                'server_process_ms'                   => $existingLog['server_process_ms'] !== null ? (float)$existingLog['server_process_ms'] : 0,
                'timestamp_tap'                       => $existingLog['timestamp_tap'] !== null ? (int)$existingLog['timestamp_tap'] : $t0,
                'timestamp_publish_or_request'        => $existingLog['timestamp_publish_or_request'] !== null ? (int)$existingLog['timestamp_publish_or_request'] : $t1,
                'timestamp_broker_or_service_receive' => $existingLog['timestamp_broker_or_service_receive'] !== null ? (int)$existingLog['timestamp_broker_or_service_receive'] : $t2,
                'timestamp_database_commit'           => $existingLog['timestamp_database_commit'] !== null ? (int)$existingLog['timestamp_database_commit'] : null,
                'waktu'                               => date('H:i:s'),
                'message'                             => 'Transaksi duplikat QoS 1 ditangani idempoten (tidak ada record ganda)',
            ],
        ];
    }

    // ------------------------------------------------------------
    // 1. VALIDASI BISNIS SETARA SISTEM A (api/check_uid.php)
    // ------------------------------------------------------------
    $activeSession = getActiveSessionState($db);
    $sessionId     = trim((string)($payload['session_id'] ?? $activeSession['id'] ?? 'sesi_1'));
    if ($sessionId === '') {
        $sessionId = $activeSession['id'] ?? 'sesi_1';
    }

    $sessionNames = [
        'sesi_1' => 'Sesi 1 (Datang / Pagi)',
        'sesi_2' => 'Sesi 2 (Setelah Ishoma / Siang)',
        'sesi_3' => 'Sesi 3 (Pulang / Penutupan)',
    ];
    $sessionName   = ($sessionId === ($activeSession['id'] ?? ''))
        ? ($activeSession['name'] ?? ($sessionNames[$sessionId] ?? ucfirst($sessionId)))
        : ($sessionNames[$sessionId] ?? ucfirst($sessionId));
    $sessionStatus = $activeSession['status'] ?? 'aktif';

    $today       = date('Y-m-d');
    $currentTime = date('H:i:s');

    // Cari acara aktif (fallback ke acara pertama jika tidak ada yang aktif)
    $activeEvent = $db->query("SELECT id, name, start_time, end_time, target_audience FROM events WHERE is_active = 1 ORDER BY id DESC LIMIT 1")->fetch();
    $hasActive   = !empty($activeEvent);
    if (!$activeEvent) {
        $activeEvent = $db->query("SELECT id, name, start_time, end_time, target_audience FROM events ORDER BY id ASC LIMIT 1")->fetch();
    }
    $eventId        = $activeEvent ? (int)$activeEvent['id'] : 1;
    $eventName      = $activeEvent ? $activeEvent['name'] : 'Kegiatan HIMA Umum';
    $startTime      = ($activeEvent && !empty($activeEvent['start_time'])) ? $activeEvent['start_time'] : '08:00:00';
    $targetAudience = $activeEvent['target_audience'] ?? 'all';

    // 1a. Cek registrasi UID di tabel students
    $stmtStu = $db->prepare("SELECT id, name, nim, category, division, position FROM students WHERE uid = ? AND is_active = 1 LIMIT 1");
    $stmtStu->execute([$uid]);
    $student = $stmtStu->fetch();

    $status        = 'error';
    $message       = '';
    $isTelat       = 0;
    $isCommittee   = false;
    $committeeRole = '';
    $dbRecordCount = 0;
    $t3            = null;
    $noteParts     = ["qos={$qos}"];
    $duplicateFlag = 0;
    $retransmitCnt = 0;

    if (!$student) {
        // Kartu tidak terdaftar -> catat di unknown_cards
        $db->beginTransaction();
        try {
            $db->prepare("
                INSERT INTO unknown_cards (uid, first_seen, last_seen, tap_count)
                VALUES (?, NOW(), NOW(), 1)
                ON DUPLICATE KEY UPDATE tap_count = tap_count + 1, last_seen = NOW()
            ")->execute([$uid]);
            $db->commit();
            $t3 = nowEpochMs();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $t3 = nowEpochMs();
            $noteParts[] = 'err_unknown_insert';
        }
        $status        = 'unknown';
        $message       = 'Kartu belum terdaftar';
        $dbRecordCount = 0;
        $noteParts[]   = 'unregistered_card';
    } else {
        // 1b. Cek kepanitiaan (setara api/check_uid.php langkah 3a, 3b, 3c)
        if ($eventId > 0) {
            try {
                $stmtComm = $db->prepare("SELECT role, division FROM event_committees WHERE event_id = ? AND student_id = ? LIMIT 1");
                $stmtComm->execute([$eventId, $student['id']]);
                $commRow = $stmtComm->fetch();
                if ($commRow) {
                    $isCommittee   = true;
                    $committeeRole = $commRow['role'];
                }
            } catch (\Throwable $e) {}
        }

        if (!$isCommittee) {
            try {
                $stmtCommAny = $db->prepare("SELECT role, division FROM event_committees WHERE student_id = ? LIMIT 1");
                $stmtCommAny->execute([$student['id']]);
                $commAny = $stmtCommAny->fetch();
                if ($commAny) {
                    $isCommittee   = true;
                    $committeeRole = $commAny['role'];
                }
            } catch (\Throwable $e) {}
        }

        if (!$isCommittee && !empty($student['position'])) {
            $posLower = strtolower($student['position']);
            $keywords = ['panitia', 'ketua', 'sie', 'koor', 'sekretaris', 'bendahara', 'pengurus', 'divisi', 'bidang'];
            foreach ($keywords as $kw) {
                if (strpos($posLower, $kw) !== false) {
                    $isCommittee   = true;
                    $committeeRole = $student['position'];
                    break;
                }
            }
        }

        // 1c. Cek kelayakan berdasarkan target_audience
        $isAllowed = false;
        $rejectMsg = '';
        if ($targetAudience === 'all') {
            $isAllowed = true;
        } elseif ($targetAudience === 'bpi_bph') {
            $cat = strtoupper(trim((string)($student['category'] ?? '')));
            if (in_array($cat, ['BPI', 'BPH'], true) || $isCommittee) {
                $isAllowed = true;
            } else {
                $rejectMsg = 'Akses Ditolak: Acara ini khusus pengurus BPI & BPH.';
            }
        } else {
            // committee_only
            if ($isCommittee) {
                $isAllowed = true;
            } else {
                $rejectMsg = 'Akses Ditolak: Hanya panitia terdaftar yang dapat presensi.';
            }
        }

        if (!$isAllowed) {
            $status        = 'not_allowed';
            $message       = $rejectMsg;
            $t3            = nowEpochMs();
            $dbRecordCount = 0;
            $noteParts[]   = 'audience=' . $targetAudience;
        } else {
            // 1d. Cek presensi ganda pada sesi & acara & tanggal yang sama
            $stmtAttend = $db->prepare("
                SELECT id FROM attendance
                WHERE student_id = ? AND event_id = ? AND tap_date = ? AND session_id = ?
                LIMIT 1
            ");
            $stmtAttend->execute([$student['id'], $eventId, $today, $sessionId]);
            $alreadyAttended = $stmtAttend->fetch();

            if ($alreadyAttended) {
                $status        = 'already_attended';
                $message       = 'Sudah absen pada ' . $sessionName;
                $t3            = nowEpochMs();
                $dbRecordCount = 1; // Record sesi untuk mahasiswa ini sudah tepat 1
                $noteParts[]   = 'already_attended';
            } else {
                // 1e. Tentukan status telat (session status 'nonaktif' atau jam > start_time pada sesi_1)
                $isServerLate = ($currentTime > $startTime) ? 1 : 0;
                $isSessionLockedLate = ($sessionStatus === 'nonaktif') ? 1 : 0;
                $isTelat = (($sessionId === 'sesi_1' && $isServerLate) || $isSessionLockedLate) ? 1 : 0;

                // 1f. Simpan transaksi presensi ke MySQL secara atomik + UNIQUE transaction_id
                $db->beginTransaction();
                try {
                    $stmtInsert = $db->prepare("
                        INSERT INTO attendance (transaction_id, student_id, event_id, session_id, session_name, uid, tap_time, tap_date, telat)
                        VALUES (?, ?, ?, ?, ?, ?, NOW(), ?, ?)
                    ");
                    $stmtInsert->execute([
                        $txId,
                        $student['id'],
                        $eventId,
                        $sessionId,
                        $sessionName,
                        $uid,
                        $today,
                        $isTelat,
                    ]);
                    $db->commit();
                    $t3            = nowEpochMs();
                    $status        = 'registered';
                    $dbRecordCount = countAttendanceByTxId($db, $txId);
                    $message       = ($isTelat ? 'Presensi (TELAT): ' : 'Presensi berhasil: ') . $student['name'];
                    $noteParts[]   = $isTelat ? 'late=1' : 'late=0';
                } catch (PDOException $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    $t3 = nowEpochMs();
                    if ($e->getCode() == 23000 || strpos($e->getMessage(), 'Duplicate entry') !== false) {
                        if (strpos($e->getMessage(), 'uniq_attendance_tx_id') !== false) {
                            // Race condition dari MQTT QoS 1 retransmission paralel
                            $duplicateFlag = 1;
                            $retransmitCnt = 1;
                            $status        = 'registered';
                            $dbRecordCount = countAttendanceByTxId($db, $txId);
                            $message       = 'Transaksi idempoten (race QoS 1 ditahan UNIQUE constraint)';
                            $noteParts[]   = 'tx_unique_guard';
                        } else {
                            // Double-tap paralel dari mahasiswa sama pada sesi sama
                            $status        = 'already_attended';
                            $dbRecordCount = 1;
                            $message       = 'Sudah absen pada ' . $sessionName;
                            $noteParts[]   = 'session_unique_guard';
                        }
                    } else {
                        $status        = 'error';
                        $dbRecordCount = 0;
                        $message       = 'Database error saat menyimpan presensi';
                        $noteParts[]   = 'db_err_' . $e->getCode();
                        error_log('[MQTT Ingest] Insert attendance failed: ' . $e->getMessage());
                    }
                }
            }
        }
    }

    $serverProcessMs = round((microtime(true) - $procStart) * 1000, 2);
    if ($t0 !== null && $t3 !== null) {
        $noteParts[] = 't_db_ms=' . ($t3 - $t0);
    }
    $notesStr = substr(implode(';', $noteParts), 0, 255);

    // ------------------------------------------------------------
    // 2. SIMPAN LOG EKSPERIMEN (15 KOLOM STANDAR AGENTS.md)
    // ------------------------------------------------------------
    try {
        $stmtLog = $db->prepare("
            INSERT INTO mqtt_experiment_logs (
                test_id, system_type, transaction_id, card_uid,
                timestamp_tap, timestamp_publish_or_request,
                timestamp_broker_or_service_receive, timestamp_database_commit,
                timestamp_dashboard_visible, transaction_status,
                database_record_count, duplicate_flag,
                payload_bytes, network_bytes, notes_or_error_code,
                device_id, qos, retransmit_count, server_process_ms,
                esp_free_heap, esp_rssi
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                duplicate_flag = 1,
                retransmit_count = retransmit_count + 1
        ");
        $stmtLog->execute([
            $testId,
            $systemType,
            $txId,
            $uid,
            $t0,
            $t1,
            $t2,
            $t3,
            $status,
            $dbRecordCount,
            $duplicateFlag,
            $payloadBytes,
            $networkBytes,
            $notesStr,
            $deviceId,
            $qos,
            $retransmitCnt,
            $serverProcessMs,
            $espFreeHeap,
            $espRssi,
        ]);
    } catch (\Throwable $logErr) {
        error_log('[MQTT Ingest] Failed writing mqtt_experiment_logs: ' . $logErr->getMessage());
    }

    return [
        'http_code' => 200,
        'response'  => [
            'success'                             => ($status !== 'error' && $status !== 'not_allowed'),
            'idempotent_replay'                   => false,
            'duplicate_flag'                      => $duplicateFlag,
            'retransmit_count'                    => $retransmitCnt,
            'database_record_count'               => $dbRecordCount,
            'transaction_id'                      => $txId,
            'test_id'                             => $testId,
            'system_type'                         => $systemType,
            'device_id'                           => $deviceId,
            'uid'                                 => $uid,
            'card_uid'                            => $uid,
            'name'                                => $student ? $student['name'] : '',
            'nim'                                 => $student ? ($student['nim'] ?? '') : '',
            'category'                            => $student ? ($student['category'] ?? 'Anggota') : '',
            'division'                            => $student ? ($student['division'] ?? '') : '',
            'status'                              => $status,
            'telat'                               => $isTelat,
            'session_id'                          => $sessionId,
            'session'                             => $sessionName,
            'event_id'                            => $eventId,
            'event_name'                          => $eventName,
            'has_active_event'                    => $hasActive,
            'is_committee'                        => $isCommittee,
            'committee_role'                      => $committeeRole,
            'waktu'                               => date('H:i:s'),
            'tap_date'                            => $today,
            'timestamp_tap'                       => $t0,
            'timestamp_publish_or_request'        => $t1,
            'timestamp_broker_or_service_receive' => $t2,
            'timestamp_database_commit'           => $t3,
            'server_process_ms'                   => $serverProcessMs,
            'payload_bytes'                       => $payloadBytes,
            'network_bytes'                       => $networkBytes,
            'message'                             => $message,
        ],
    ];
}

/**
 * Update telemetri sisi perangkat ESP32 (RTT, heap, RSSI, response wire bytes).
 */
function processMqttTelemetry(PDO $db, array $payload): array
{
    $txId = preg_replace('/[^A-Za-z0-9._-]/', '', trim((string)($payload['transaction_id'] ?? '')));
    if ($txId === '') {
        return [
            'http_code' => 400,
            'response'  => ['success' => false, 'message' => 'transaction_id wajib diisi'],
        ];
    }

    $rttMs      = isset($payload['esp_rtt_ms']) && is_numeric($payload['esp_rtt_ms']) && (int)$payload['esp_rtt_ms'] >= 0
        ? (int)$payload['esp_rtt_ms']
        : null;
    $freeHeap   = isset($payload['esp_free_heap']) && is_numeric($payload['esp_free_heap']) ? (int)$payload['esp_free_heap'] : null;
    $rssi       = isset($payload['esp_rssi']) && is_numeric($payload['esp_rssi']) ? (int)$payload['esp_rssi'] : null;
    $extraBytes = isset($payload['response_network_bytes']) && is_numeric($payload['response_network_bytes'])
        ? max(0, (int)$payload['response_network_bytes'])
        : 0;

    // Pertahankan esp_rtt_ms pertama yang valid (COALESCE(esp_rtt_ms, ?)) agar replay tidak menimpa RTT asli dengan 0
    $stmt = $db->prepare("
        UPDATE mqtt_experiment_logs
        SET esp_rtt_ms    = COALESCE(esp_rtt_ms, ?),
            esp_free_heap = COALESCE(esp_free_heap, ?),
            esp_rssi      = COALESCE(esp_rssi, ?),
            network_bytes = network_bytes + ?
        WHERE transaction_id = ?
    ");
    $stmt->execute([$rttMs, $freeHeap, $rssi, $extraBytes, $txId]);

    return [
        'http_code' => 200,
        'response'  => [
            'success'        => true,
            'updated_rows'   => $stmt->rowCount(),
            'transaction_id' => $txId,
        ],
    ];
}

/**
 * Sinkronisasi status online/offline ESP32 (termasuk LWT) ke esp_heartbeat.txt fallback.
 */
function processDeviceStatus(array $payload): array
{
    $status   = strtolower(trim((string)($payload['status'] ?? 'offline')));
    $deviceId = preg_replace('/[^A-Za-z0-9._-]/', '', trim((string)($payload['device_id'] ?? 'esp32-1')));
    $ip       = trim((string)($payload['ip'] ?? $deviceId));
    $file     = __DIR__ . '/../esp_heartbeat.txt';

    if ($status === 'online') {
        @file_put_contents($file, time() . '|' . $ip, LOCK_EX);
    } else {
        // Set timestamp 0 agar fallback polling langsung tahu perangkat OFFLINE (LWT)
        @file_put_contents($file, '0|' . $ip, LOCK_EX);
    }

    return [
        'http_code' => 200,
        'response'  => [
            'success'   => true,
            'device_id' => $deviceId,
            'status'    => $status,
        ],
    ];
}

// Entrypoint HTTP
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    setCorsHeaders();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        sendJSON(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
    }

    if (!verifyMqttBridgeAccess()) {
        sendJSON(['success' => false, 'message' => 'Unauthorized: X-Bridge-Secret atau API Key tidak valid'], 401);
    }

    $rawBody = file_get_contents('php://input');
    $body    = json_decode($rawBody !== false ? $rawBody : '', true);
    if (!is_array($body)) {
        sendJSON(['success' => false, 'message' => 'Payload JSON tidak valid'], 400);
    }

    $action  = strtolower(trim((string)($body['action'] ?? 'tap')));
    $payload = (isset($body['payload']) && is_array($body['payload'])) ? $body['payload'] : $body;
    $db      = getDB();

    if ($action === 'telemetry') {
        $res = processMqttTelemetry($db, $payload);
        sendJSON($res['response'], $res['http_code']);
    }

    if ($action === 'device_status') {
        $res = processDeviceStatus($payload);
        sendJSON($res['response'], $res['http_code']);
    }

    $res = processMqttTap($db, $payload);
    sendJSON($res['response'], $res['http_code']);
}
