<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// Deterministic constants before loading config.php
if (!defined('MQTT_TOPIC_PREFIX')) {
    define('MQTT_TOPIC_PREFIX', 'himatif/presensi');
}
if (!defined('EMQX_WEBHOOK_SECRET')) {
    define('EMQX_WEBHOOK_SECRET', 'unit_test_webhook_secret_xyz');
}
if (!defined('EMQX_API_KEY')) {
    define('EMQX_API_KEY', '');
}
if (!defined('EMQX_API_SECRET')) {
    define('EMQX_API_SECRET', '');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/mqtt_helper.php';
require_once __DIR__ . '/../api/mqtt_webhook.php';
require_once __DIR__ . '/../api/mqtt_metrics.php';

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        $expStr = var_export($expected, true);
        $actStr = var_export($actual, true);
        throw new RuntimeException("Assertion failed: {$message}\nExpected: {$expStr}\nActual:   {$actStr}");
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("Assertion failed: {$message}");
    }
}

function createTestDb(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $pdo->exec('
        CREATE TABLE students (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            uid VARCHAR(50) NOT NULL UNIQUE,
            name VARCHAR(100) NOT NULL,
            nim VARCHAR(20) DEFAULT NULL,
            category VARCHAR(20) NOT NULL DEFAULT "Anggota",
            division VARCHAR(100) DEFAULT NULL,
            position VARCHAR(100) DEFAULT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(150) NOT NULL,
            description TEXT DEFAULT NULL,
            event_date DATE NOT NULL,
            start_time TIME DEFAULT "08:00:00",
            end_time TIME DEFAULT NULL,
            target_audience VARCHAR(30) NOT NULL DEFAULT "all",
            is_active INTEGER NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE event_committees (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event_id INTEGER NOT NULL,
            student_id INTEGER NOT NULL,
            role VARCHAR(100) NOT NULL,
            division VARCHAR(100) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(event_id, student_id)
        );

        CREATE TABLE attendance (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id INTEGER NOT NULL,
            event_id INTEGER DEFAULT NULL,
            session_id VARCHAR(30) DEFAULT "sesi_1",
            session_name VARCHAR(60) DEFAULT "Sesi 1 (Datang)",
            telat INTEGER NOT NULL DEFAULT 0,
            uid VARCHAR(50) NOT NULL,
            tap_time DATETIME NOT NULL,
            tap_date DATE NOT NULL,
            UNIQUE(student_id, event_id, tap_date, session_id)
        );

        CREATE TABLE unknown_cards (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            uid VARCHAR(50) NOT NULL UNIQUE,
            first_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            tap_count INTEGER NOT NULL DEFAULT 1
        );

        CREATE TABLE app_settings (
            setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE mqtt_metrics (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            req_id INTEGER NOT NULL DEFAULT 0,
            device_id VARCHAR(64) NOT NULL DEFAULT "",
            uid VARCHAR(50) NOT NULL DEFAULT "",
            tap_status VARCHAR(32) NOT NULL DEFAULT "",
            qos INTEGER NOT NULL DEFAULT 1,
            payload_bytes INTEGER NOT NULL DEFAULT 0,
            server_process_ms REAL NOT NULL DEFAULT 0,
            emqx_publish_ms REAL NOT NULL DEFAULT 0,
            esp_rtt_ms INTEGER DEFAULT NULL,
            esp_free_heap INTEGER DEFAULT NULL,
            esp_rssi INTEGER DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
    ');

    return $pdo;
}

function runPhpSnippet(string $code, string $stdin = ''): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open([PHP_BINARY, '-r', $code], $descriptors, $pipes);
    assertTrue(is_resource($proc), 'Failed to spawn PHP subprocess');
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    return ['code' => $exitCode, 'stdout' => (string)$stdout, 'stderr' => (string)$stderr];
}

function test_webhook_secret_rejects_missing_or_wrong_secret(): void
{
    assertSame(false, verifyWebhookSecret(null, 'top-secret'), 'Null provided secret must fail');
    assertSame(false, verifyWebhookSecret('', 'top-secret'), 'Empty provided secret must fail');
    assertSame(false, verifyWebhookSecret('wrong-secret', 'top-secret'), 'Wrong provided secret must fail');
    assertSame(false, verifyWebhookSecret('top-secret', ''), 'Empty expected secret must fail (never allow unconfigured webhook)');
    assertSame(false, verifyWebhookSecret('', ''), 'Both empty must fail');
    assertSame(true, verifyWebhookSecret('top-secret', 'top-secret'), 'Exact secret match must pass');

    // Verify HTTP entrypoint rejects unauthorized request before touching DB/EMQX
    $targetFile = realpath(__DIR__ . '/../api/mqtt_webhook.php');
    assertTrue(is_string($targetFile) && $targetFile !== '', 'api/mqtt_webhook.php must exist');

    $codeNoSecret = sprintf(
        'register_shutdown_function(function(){ fwrite(STDERR, "HTTP_CODE=" . http_response_code()); }); define("EMQX_WEBHOOK_SECRET", "prod_secret_123"); $_SERVER["SCRIPT_FILENAME"] = %s; $_SERVER["REQUEST_METHOD"] = "POST"; require %s;',
        var_export($targetFile, true),
        var_export($targetFile, true)
    );
    $resMissing = runPhpSnippet($codeNoSecret);
    assertSame(0, $resMissing['code'], 'Missing secret should exit cleanly');
    assertSame('HTTP_CODE=401', $resMissing['stderr'], 'Missing secret must set HTTP 401');
    $bodyMissing = json_decode($resMissing['stdout'], true);
    assertTrue(is_array($bodyMissing), 'Missing secret must output JSON');
    assertSame(false, $bodyMissing['success'] ?? null, 'Missing secret must return success=false');

    $codeWrongSecret = sprintf(
        'register_shutdown_function(function(){ fwrite(STDERR, "HTTP_CODE=" . http_response_code()); }); define("EMQX_WEBHOOK_SECRET", "prod_secret_123"); $_SERVER["SCRIPT_FILENAME"] = %s; $_SERVER["REQUEST_METHOD"] = "POST"; $_SERVER["HTTP_X_WEBHOOK_SECRET"] = "wrong"; require %s;',
        var_export($targetFile, true),
        var_export($targetFile, true)
    );
    $resWrong = runPhpSnippet($codeWrongSecret);
    assertSame(0, $resWrong['code'], 'Wrong secret should exit cleanly');
    assertSame('HTTP_CODE=401', $resWrong['stderr'], 'Wrong secret must set HTTP 401');
    $bodyWrong = json_decode($resWrong['stdout'], true);
    assertTrue(is_array($bodyWrong), 'Wrong secret must output JSON');
    assertSame(false, $bodyWrong['success'] ?? null, 'Wrong secret must return success=false');

    // Verify GET method rejected with 405
    $codeGet = sprintf(
        'register_shutdown_function(function(){ fwrite(STDERR, "HTTP_CODE=" . http_response_code()); }); define("EMQX_WEBHOOK_SECRET", "prod_secret_123"); $_SERVER["SCRIPT_FILENAME"] = %s; $_SERVER["REQUEST_METHOD"] = "GET"; require %s;',
        var_export($targetFile, true),
        var_export($targetFile, true)
    );
    $resGet = runPhpSnippet($codeGet);
    assertSame(0, $resGet['code'], 'GET should exit cleanly');
    assertSame('HTTP_CODE=405', $resGet['stderr'], 'GET must set HTTP 405');
    $bodyGet = json_decode($resGet['stdout'], true);
    assertTrue(is_array($bodyGet) && ($bodyGet['success'] ?? null) === false, 'GET must return success=false');

    // Verify valid secret with empty/malformed body returns 400 before touching DB
    $codeBadBody = sprintf(
        'register_shutdown_function(function(){ fwrite(STDERR, "HTTP_CODE=" . http_response_code()); }); define("EMQX_WEBHOOK_SECRET", "prod_secret_123"); $_SERVER["SCRIPT_FILENAME"] = %s; $_SERVER["REQUEST_METHOD"] = "POST"; $_SERVER["HTTP_X_WEBHOOK_SECRET"] = "prod_secret_123"; require %s;',
        var_export($targetFile, true),
        var_export($targetFile, true)
    );
    $resBadBody = runPhpSnippet($codeBadBody);
    assertSame(0, $resBadBody['code'], 'Malformed/empty body should exit cleanly');
    assertSame('HTTP_CODE=400', $resBadBody['stderr'], 'Malformed/empty body must set HTTP 400');
    $bodyBad = json_decode($resBadBody['stdout'], true);
    assertTrue(is_array($bodyBad) && ($bodyBad['success'] ?? null) === false, 'Malformed/empty body must return success=false');
}

function test_envelope_parses_emqx_stringified_payload_and_raw_object_and_rejects_bad_json(): void
{
    // 1. EMQX Rule Engine envelope with JSON-encoded string payload
    $innerJson = '{"device_id":"esp8266-1","uid":"A1B2C3D4","req_id":10}';
    $envelopeStr = json_encode([
        'topic'   => 'himatif/presensi/tap',
        'payload' => $innerJson,
    ]);
    $parsed1 = parseWebhookEnvelope($envelopeStr);
    assertSame('himatif/presensi/tap', $parsed1['topic'], 'Envelope topic must match');
    assertSame('A1B2C3D4', $parsed1['payload']['uid'] ?? null, 'Decoded inner payload uid must match');
    assertSame(10, $parsed1['payload']['req_id'] ?? null, 'Decoded inner payload req_id must match');
    assertSame(strlen($innerJson), $parsed1['payload_bytes'], 'payload_bytes must be byte length of MQTT payload string, not outer envelope');

    // 2. EMQX envelope with object payload
    $envelopeObj = json_encode([
        'topic'   => 'himatif/presensi/metrics/rtt',
        'payload' => ['device_id' => 'esp8266-1', 'req_id' => 10, 'rtt_ms' => 128],
    ]);
    $parsed2 = parseWebhookEnvelope($envelopeObj);
    assertSame('himatif/presensi/metrics/rtt', $parsed2['topic'], 'Object envelope topic must match');
    assertSame(128, $parsed2['payload']['rtt_ms'] ?? null, 'Object payload rtt_ms must match');
    assertTrue($parsed2['payload_bytes'] > 0 && $parsed2['payload_bytes'] < strlen($envelopeObj), 'payload_bytes should measure inner payload');

    // 3. Direct JSON object without envelope (tap default topic)
    $rawTap = '{"device_id":"esp-2","uid":"11223344","req_id":5}';
    $parsed3 = parseWebhookEnvelope($rawTap);
    assertSame(MQTT_TOPIC_PREFIX . '/tap', $parsed3['topic'], 'Direct tap object defaults to prefix/tap');
    assertSame('11223344', $parsed3['payload']['uid'] ?? null, 'Direct tap uid must match');
    assertSame(strlen($rawTap), $parsed3['payload_bytes'], 'Direct tap payload_bytes must match raw payload bytes');

    // 4. Direct JSON object without envelope (rtt default topic when rtt_ms present without uid)
    $rawRtt = '{"device_id":"esp-2","req_id":5,"rtt_ms":99}';
    $parsed4 = parseWebhookEnvelope($rawRtt);
    assertSame(MQTT_TOPIC_PREFIX . '/metrics/rtt', $parsed4['topic'], 'Direct RTT object defaults to prefix/metrics/rtt');
    assertSame(99, $parsed4['payload']['rtt_ms'] ?? null, 'Direct RTT rtt_ms must match');

    // 5. Rejects empty, malformed JSON, non-object JSON, malformed inner payload
    $badInputs = [
        '',
        '   ',
        '{invalid json',
        '[1,2,3]',
        '"just a string"',
        '{"topic":"himatif/presensi/tap","payload":"not-json"}',
        '{"topic":"himatif/presensi/tap","payload":12345}',
        '{"topic":"himatif/presensi/tap","payload":"[1,2,3]"}',
    ];
    foreach ($badInputs as $bad) {
        $threw = false;
        try {
            parseWebhookEnvelope($bad);
        } catch (InvalidArgumentException $e) {
            $threw = true;
        }
        assertTrue($threw, 'Malformed input must throw InvalidArgumentException: ' . $bad);
    }
}

function test_unknown_uid_inserts_unknown_cards_and_publishes_unknown_response_and_live(): void
{
    $db = createTestDb();
    $db->exec("INSERT INTO events (name, event_date, start_time, target_audience, is_active) VALUES ('Rapat Kerja', '2026-12-09', '23:59:59', 'all', 1)");

    $published = [];
    $publisher = function (string $topic, array|string $payload, int $qos = 1, bool $retain = false) use (&$published): array {
        $published[] = ['topic' => $topic, 'payload' => $payload, 'qos' => $qos, 'retain' => $retain];
        return ['ok' => true, 'http_code' => 200, 'publish_ms' => 12.34, 'payload_bytes' => 100, 'error' => null];
    };

    $res1 = processMqttTap($db, [
        'device_id' => 'esp8266-1',
        'uid'       => ' deadbeef ',
        'req_id'    => 1,
        'heap'      => 31000,
        'rssi'      => -65,
        'qos'       => 1,
    ], 72, $publisher);

    assertSame('unknown', $res1['status'], 'Unknown card must return status=unknown');
    assertSame('DEADBEEF', $res1['uid'], 'UID must be trimmed and uppercased');
    assertSame(2, count($published), 'Unknown card must publish to response and live topics');

    assertSame(MQTT_TOPIC_PREFIX . '/response/esp8266-1', $published[0]['topic'], 'First publish must target device response topic');
    assertSame(1, $published[0]['qos'], 'Response topic QoS must be 1');
    assertSame(false, $published[0]['retain'], 'Response topic retain must be false');
    assertSame('unknown', $published[0]['payload']['status'], 'Response payload status must be unknown');
    assertSame(1, $published[0]['payload']['req_id'], 'Response payload req_id must match');
    assertSame(false, $published[0]['payload']['telat'], 'Response payload telat must be bool false');

    assertSame(MQTT_TOPIC_PREFIX . '/live', $published[1]['topic'], 'Second publish must target live topic');
    assertSame('tap', $published[1]['payload']['type'], 'Live payload type must be tap');
    assertSame('unknown', $published[1]['payload']['status'], 'Live payload status must be unknown');
    assertSame(72, $published[1]['payload']['metrics']['payload_bytes'], 'Live metrics payload_bytes must match');

    $unk = $db->query("SELECT uid, tap_count FROM unknown_cards WHERE uid = 'DEADBEEF'")->fetch();
    assertTrue(is_array($unk), 'unknown_cards row must exist');
    assertSame(1, (int)$unk['tap_count'], 'First unknown tap_count must be 1');

    // Tap again to verify SQLite upsert increments tap_count
    processMqttTap($db, ['device_id' => 'esp8266-1', 'uid' => 'DEADBEEF', 'req_id' => 2], 60, $publisher);
    $unk2 = $db->query("SELECT tap_count FROM unknown_cards WHERE uid = 'DEADBEEF'")->fetch();
    assertSame(2, (int)$unk2['tap_count'], 'Second unknown tap must increment tap_count to 2');

    $metricCount = (int)$db->query("SELECT COUNT(*) FROM mqtt_metrics WHERE tap_status = 'unknown'")->fetchColumn();
    assertSame(2, $metricCount, 'Each unknown tap must log a row to mqtt_metrics');
}

function test_non_committee_rejected_when_event_is_committee_only(): void
{
    $db = createTestDb();
    $db->exec("INSERT INTO events (name, event_date, start_time, target_audience, is_active) VALUES ('Rapat Panitia', '2026-12-09', '23:59:59', 'committee_only', 1)");
    $db->exec("INSERT INTO students (uid, name, nim, category, position, is_active) VALUES ('AA11BB22', 'Budi Anggota', '2401001', 'Anggota', 'Anggota Biasa', 1)");

    $published = [];
    $publisher = function (string $topic, array|string $payload, int $qos = 1, bool $retain = false) use (&$published): array {
        $published[] = ['topic' => $topic, 'payload' => $payload, 'qos' => $qos, 'retain' => $retain];
        return ['ok' => true, 'http_code' => 200, 'publish_ms' => 9.5, 'payload_bytes' => 90, 'error' => null];
    };

    $res = processMqttTap($db, [
        'device_id' => 'esp8266-1',
        'uid'       => 'AA11BB22',
        'req_id'    => 3,
    ], 68, $publisher);

    assertSame('not_allowed', $res['status'], 'Non-committee must be rejected for committee_only event');
    assertSame(0, (int)$db->query('SELECT COUNT(*) FROM attendance')->fetchColumn(), 'Rejected tap must not insert attendance');
    assertSame(2, count($published), 'Rejected tap must still publish response and live');
    assertSame('not_allowed', $published[0]['payload']['status'], 'Response status must be not_allowed');
    assertSame('not_allowed', $published[1]['payload']['status'], 'Live status must be not_allowed');

    $metric = $db->query('SELECT tap_status FROM mqtt_metrics ORDER BY id DESC LIMIT 1')->fetch();
    assertSame('not_allowed', $metric['tap_status'] ?? null, 'mqtt_metrics must log not_allowed');
}

function test_valid_committee_tap_registers_attendance_records_metric_and_publishes_two_topics(): void
{
    $db = createTestDb();
    $db->exec("INSERT INTO events (id, name, event_date, start_time, target_audience, is_active) VALUES (1, 'Dies Natalis', '2026-12-09', '23:59:59', 'committee_only', 1)");
    $db->exec("INSERT INTO students (id, uid, name, nim, category, division, position, is_active) VALUES (10, 'CAFEBABE', 'Siti Panitia', '2401010', 'BPH', 'Acara', 'Anggota', 1)");
    $db->exec("INSERT INTO event_committees (event_id, student_id, role, division) VALUES (1, 10, 'Sie Acara', 'Acara')");
    saveActiveSessionState($db, 'sesi_1', 'Sesi 1 (Datang / Pagi)', 'aktif');

    $published = [];
    $publisher = function (string $topic, array|string $payload, int $qos = 1, bool $retain = false) use (&$published): array {
        $published[] = ['topic' => $topic, 'payload' => $payload, 'qos' => $qos, 'retain' => $retain];
        return ['ok' => true, 'http_code' => 200, 'publish_ms' => 14.75, 'payload_bytes' => 150, 'error' => null];
    };

    $res = processMqttTap($db, [
        'device_id' => 'esp_lab-01!@#',
        'uid'       => 'cafebabe',
        'req_id'    => 7,
        'ts_esp'    => 123456,
        'heap'      => 32100,
        'rssi'      => -62,
        'qos'       => 1,
    ], 94, $publisher);

    assertSame('registered', $res['status'], 'Valid committee tap must return registered');
    assertSame(false, $res['telat'], 'Tap before start_time in aktif session must not be telat');
    assertSame('Sie Acara', $res['role'], 'Committee role must be returned');

    $att = $db->query('SELECT student_id, event_id, session_id, session_name, uid, telat FROM attendance')->fetch();
    assertTrue(is_array($att), 'Attendance row must be inserted');
    assertSame(10, (int)$att['student_id'], 'student_id must match');
    assertSame(1, (int)$att['event_id'], 'event_id must match');
    assertSame('sesi_1', $att['session_id'], 'session_id must match active session');
    assertSame('CAFEBABE', $att['uid'], 'uid must match');
    assertSame(0, (int)$att['telat'], 'telat column must be 0');

    assertSame(2, count($published), 'Must publish to exactly two topics');
    assertSame(MQTT_TOPIC_PREFIX . '/response/esp_lab-01', $published[0]['topic'], 'Device ID must be sanitized in response topic');
    assertSame(1, $published[0]['qos'], 'Response QoS must be 1');
    assertSame(false, $published[0]['retain'], 'Response retain must be false');

    $respKeys = array_keys($published[0]['payload']);
    $expectedRespKeys = ['req_id', 'status', 'uid', 'name', 'nim', 'role', 'session_id', 'session', 'event_name', 'telat', 'waktu', 'server_ms', 'message'];
    assertSame($expectedRespKeys, $respKeys, 'Response payload must contain exact pinned JSON keys');
    assertSame('Siti Panitia', $published[0]['payload']['name'], 'Response name must match');
    assertSame('2401010', $published[0]['payload']['nim'], 'Response nim must match');
    assertSame('Dies Natalis', $published[0]['payload']['event_name'], 'Response event_name must match');

    assertSame(MQTT_TOPIC_PREFIX . '/live', $published[1]['topic'], 'Second publish must go to live topic');
    assertSame('tap', $published[1]['payload']['type'], 'Live payload type must be tap');
    assertSame('esp_lab-01', $published[1]['payload']['device_id'], 'Live device_id must be sanitized');
    assertSame(14.75, $published[1]['payload']['metrics']['publish_ms'], 'Live metrics must capture publish_ms');
    assertSame(32100, $published[1]['payload']['metrics']['heap'], 'Live metrics must capture heap');
    assertSame(-62, $published[1]['payload']['metrics']['rssi'], 'Live metrics must capture rssi');

    $metric = $db->query('SELECT * FROM mqtt_metrics ORDER BY id DESC LIMIT 1')->fetch();
    assertSame(7, (int)$metric['req_id'], 'Metric req_id must match');
    assertSame('esp_lab-01', $metric['device_id'], 'Metric device_id must match');
    assertSame('registered', $metric['tap_status'], 'Metric tap_status must match');
    assertSame(94, (int)$metric['payload_bytes'], 'Metric payload_bytes must match');
    assertSame(14.75, (float)$metric['emqx_publish_ms'], 'Metric emqx_publish_ms must match');
    assertSame(32100, (int)$metric['esp_free_heap'], 'Metric esp_free_heap must match');
    assertSame(-62, (int)$metric['esp_rssi'], 'Metric esp_rssi must match');
}

function test_duplicate_tap_returns_already_attended_without_error(): void
{
    $db = createTestDb();
    $db->exec("INSERT INTO events (id, name, event_date, start_time, target_audience, is_active) VALUES (1, 'Seminar', '2026-12-09', '23:59:59', 'all', 1)");
    $db->exec("INSERT INTO students (id, uid, name, nim, category, is_active) VALUES (20, '1234ABCD', 'Andi', '2401020', 'Anggota', 1)");
    $db->exec("INSERT INTO students (id, uid, name, nim, category, is_active) VALUES (21, 'RACE0001', 'Rina Race', '2401021', 'Anggota', 1)");

    $published = [];
    $publisher = function (string $topic, array|string $payload, int $qos = 1, bool $retain = false) use (&$published): array {
        $published[] = ['topic' => $topic, 'payload' => $payload];
        return ['ok' => true, 'http_code' => 200, 'publish_ms' => 8.0, 'payload_bytes' => 80, 'error' => null];
    };

    // 1. Standard duplicate tap (caught by SELECT check)
    $first = processMqttTap($db, ['device_id' => 'esp8266-1', 'uid' => '1234ABCD', 'req_id' => 1], 64, $publisher);
    assertSame('registered', $first['status'], 'First tap must register');

    $second = processMqttTap($db, ['device_id' => 'esp8266-1', 'uid' => '1234ABCD', 'req_id' => 2], 64, $publisher);
    assertSame('already_attended', $second['status'], 'Second tap must return already_attended');
    assertSame(1, (int)$db->query("SELECT COUNT(*) FROM attendance WHERE uid = '1234ABCD'")->fetchColumn(), 'Attendance must remain 1 row');

    // 2. Simulated QoS 1 concurrent duplicate INSERT race (UNIQUE constraint PDOException)
    $db->exec("
        CREATE TRIGGER simulate_qos1_race
        BEFORE INSERT ON attendance
        WHEN NEW.uid = 'RACE0001'
        BEGIN
            SELECT RAISE(ABORT, 'UNIQUE constraint failed: attendance.student_id, attendance.event_id, attendance.tap_date, attendance.session_id');
        END;
    ");
    $raceRes = processMqttTap($db, ['device_id' => 'esp8266-1', 'uid' => 'RACE0001', 'req_id' => 3], 64, $publisher);
    assertSame('already_attended', $raceRes['status'], 'UNIQUE constraint race during INSERT must gracefully return already_attended');
}

function test_nonaktif_session_marks_tap_as_telat_1(): void
{
    $db = createTestDb();
    $db->exec("INSERT INTO events (id, name, event_date, start_time, target_audience, is_active) VALUES (1, 'Workshop', '2026-12-09', '23:59:59', 'all', 1)");
    $db->exec("INSERT INTO students (id, uid, name, nim, category, is_active) VALUES (30, 'FACE0001', 'Dina Telat', '2401030', 'BPI', 1)");
    saveActiveSessionState($db, 'sesi_2', 'Sesi 2 (Setelah Ishoma / Siang)', 'nonaktif');

    $published = [];
    $publisher = function (string $topic, array|string $payload, int $qos = 1, bool $retain = false) use (&$published): array {
        $published[] = ['topic' => $topic, 'payload' => $payload];
        return ['ok' => true, 'http_code' => 200, 'publish_ms' => 11.0, 'payload_bytes' => 110, 'error' => null];
    };

    $res = processMqttTap($db, ['device_id' => 'esp8266-1', 'uid' => 'FACE0001', 'req_id' => 9], 70, $publisher);

    assertSame('registered', $res['status'], 'Tap in nonaktif session must still register');
    assertSame(true, $res['telat'], 'Tap in nonaktif session must mark telat=true');
    assertSame(true, $published[0]['payload']['telat'], 'Response payload must have telat=true');
    assertSame(true, $published[1]['payload']['telat'], 'Live payload must have telat=true');

    $telatDb = (int)$db->query("SELECT telat FROM attendance WHERE uid = 'FACE0001'")->fetchColumn();
    assertSame(1, $telatDb, 'Database attendance.telat must be 1');
}

function test_rtt_message_updates_existing_metric_row(): void
{
    $db = createTestDb();
    $db->exec("
        INSERT INTO mqtt_metrics (req_id, device_id, uid, tap_status, qos, payload_bytes, server_process_ms, emqx_publish_ms, esp_free_heap, esp_rssi)
        VALUES
            (11, 'esp8266-1', 'AABBCCDD', 'registered', 1, 80, 12.5, 22.0, 31000, -60),
            (11, 'esp8266-1', 'AABBCCDD', 'already_attended', 1, 80, 10.0, 20.0, 30900, -61)
    ");

    $updated = processMqttRtt($db, [
        'device_id' => 'esp8266-1',
        'req_id'    => 11,
        'rtt_ms'    => 145,
        'heap'      => 30200,
    ]);
    assertSame(true, $updated, 'Valid RTT update must return true');

    $rows = $db->query('SELECT id, esp_rtt_ms, esp_free_heap FROM mqtt_metrics ORDER BY id ASC')->fetchAll();
    assertSame(null, $rows[0]['esp_rtt_ms'], 'Older matching row should not be modified');
    assertSame(145, (int)$rows[1]['esp_rtt_ms'], 'Most recent matching row must get esp_rtt_ms=145');
    assertSame(30200, (int)$rows[1]['esp_free_heap'], 'Most recent matching row must update esp_free_heap when heap > 0');

    // Invalid inputs / missing row return false
    assertSame(false, processMqttRtt($db, ['device_id' => 'esp8266-1', 'req_id' => 999, 'rtt_ms' => 100]), 'Non-existent row returns false');
    assertSame(false, processMqttRtt($db, ['device_id' => '', 'req_id' => 11, 'rtt_ms' => 100]), 'Empty device_id returns false');
    assertSame(false, processMqttRtt($db, ['device_id' => 'esp8266-1', 'req_id' => 11]), 'Missing rtt_ms returns false');
}

function test_fetch_mqtt_metrics_summary_aggregates_accurately(): void
{
    $db = createTestDb();
    $db->exec("
        INSERT INTO mqtt_metrics (req_id, device_id, uid, tap_status, qos, payload_bytes, server_process_ms, emqx_publish_ms, esp_rtt_ms, esp_free_heap, esp_rssi)
        VALUES
            (1, 'esp-1', 'U1', 'registered', 1, 80, 10.0, 20.0, 100, 30000, -60),
            (2, 'esp-1', 'U2', 'registered', 1, 100, 20.0, 40.0, 200, 32000, -62),
            (3, 'esp-1', 'U3', 'unknown',    1, 120, 30.0, 60.0, NULL, 34000, -64)
    ");

    $result = fetchMqttMetricsSummary($db, 50);
    $s = $result['summary'];

    assertSame(3, $s['count'], 'count must be 3');
    assertSame(150.0, $s['avg_rtt_ms'], 'avg_rtt_ms must average non-null RTT rows (100, 200 -> 150.0)');
    assertSame(100, $s['min_rtt_ms'], 'min_rtt_ms must be 100');
    assertSame(200, $s['max_rtt_ms'], 'max_rtt_ms must be 200');
    assertSame(20.0, $s['avg_server_ms'], 'avg_server_ms must be 20.0');
    assertSame(40.0, $s['avg_publish_ms'], 'avg_publish_ms must be 40.0');
    assertSame(100.0, $s['avg_payload_bytes'], 'avg_payload_bytes must be 100.0');
    assertSame(32000.0, $s['avg_heap'], 'avg_heap must be 32000.0');

    assertSame(3, count($result['data']), 'data must contain all 3 rows');
    assertSame(3, (int)$result['data'][0]['req_id'], 'data must be ordered newest first (id DESC)');

    // Verify HTTP endpoint enforces checkApiAuth()
    $targetFile = realpath(__DIR__ . '/../api/mqtt_metrics.php');
    assertTrue(is_string($targetFile) && $targetFile !== '', 'api/mqtt_metrics.php must exist');
    $code = sprintf(
        '$_SERVER["SCRIPT_FILENAME"] = %s; $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REMOTE_ADDR"] = "203.0.113.10"; require %s;',
        var_export($targetFile, true),
        var_export($targetFile, true)
    );
    $res = runPhpSnippet($code);
    assertSame(0, $res['code'], 'Unauthenticated GET to mqtt_metrics.php should exit cleanly');
    $body = json_decode($res['stdout'], true);
    assertTrue(is_array($body) && ($body['success'] ?? null) === false, 'Unauthenticated GET to mqtt_metrics.php must fail');
}

function test_metrics_row_exists_before_response_publish_eliminating_rtt_race(): void
{
    $db = createTestDb();
    $db->exec("INSERT INTO events (id, name, event_date, start_time, target_audience, is_active) VALUES (1, 'Rapat Pleno', '2026-12-09', '23:59:59', 'all', 1)");
    $db->exec("INSERT INTO students (id, uid, name, nim, category, is_active) VALUES (40, 'FEEDBEEF', 'Budi Cepat', '2401040', 'BPH', 1)");

    $rttUpdatedInsideCallback = false;
    $publisher = function (string $topic, array|string $payload, int $qos = 1, bool $retain = false) use ($db, &$rttUpdatedInsideCallback): array {
        if ($topic === MQTT_TOPIC_PREFIX . '/response/esp8266-1') {
            $rttUpdatedInsideCallback = processMqttRtt($db, [
                'device_id' => 'esp8266-1',
                'req_id'    => 77,
                'rtt_ms'    => 88,
                'heap'      => 29800,
            ]);
        }
        return ['ok' => true, 'http_code' => 200, 'publish_ms' => 16.25, 'payload_bytes' => 120, 'error' => null];
    };

    $res = processMqttTap($db, [
        'device_id' => 'esp8266-1',
        'uid'       => 'FEEDBEEF',
        'req_id'    => 77,
        'heap'      => 30100,
        'rssi'      => -58,
        'qos'       => 1,
    ], 86, $publisher);

    assertSame('registered', $res['status'], 'Tap must register normally');
    assertSame(true, $rttUpdatedInsideCallback, 'RTT update inside response publisher callback must immediately succeed');

    $metric = $db->query('SELECT esp_rtt_ms, emqx_publish_ms, esp_free_heap FROM mqtt_metrics WHERE req_id = 77 LIMIT 1')->fetch();
    assertTrue(is_array($metric), 'Metric row must exist');
    assertSame(88, (int)$metric['esp_rtt_ms'], 'esp_rtt_ms persisted during response callback must be preserved');
    assertSame(16.25, (float)$metric['emqx_publish_ms'], 'emqx_publish_ms must be updated after response publish');
    assertSame(29800, (int)$metric['esp_free_heap'], 'Updated heap from RTT callback must remain intact');
}

function test_route_webhook_ignores_non_allowlisted_topics_and_rejects_empty_uid(): void
{
    $db = createTestDb();
    $db->exec("INSERT INTO events (id, name, event_date, start_time, target_audience, is_active) VALUES (1, 'Uji Allowlist', '2026-12-09', '23:59:59', 'all', 1)");

    $publishCalls = 0;
    $publisher = function (string $topic, array|string $payload, int $qos = 1, bool $retain = false) use (&$publishCalls): array {
        $publishCalls++;
        return ['ok' => true, 'http_code' => 200, 'publish_ms' => 5.0, 'payload_bytes' => 50, 'error' => null];
    };

    // 1. Non-allowlisted topics must be ignored without DB writes or publishes
    foreach ([
        MQTT_TOPIC_PREFIX . '/live',
        MQTT_TOPIC_PREFIX . '/response/esp8266-1',
        MQTT_TOPIC_PREFIX . '/config/session',
        MQTT_TOPIC_PREFIX . '/device/esp8266-1/status',
    ] as $ignoredTopic) {
        $resIgnored = routeWebhookMessage($db, $ignoredTopic, ['uid' => 'BADLOOP', 'device_id' => 'esp8266-1'], 40, $publisher);
        assertSame(true, $resIgnored['success'] ?? null, 'Ignored topic must return success=true');
        assertSame(true, $resIgnored['ignored'] ?? null, 'Ignored topic must return ignored=true');
        assertSame($ignoredTopic, $resIgnored['topic'] ?? null, 'Ignored response must echo topic');
    }

    assertSame(0, $publishCalls, 'Ignored topics must never publish');
    assertSame(0, (int)$db->query('SELECT COUNT(*) FROM unknown_cards')->fetchColumn(), 'Ignored topics must not touch unknown_cards');
    assertSame(0, (int)$db->query('SELECT COUNT(*) FROM mqtt_metrics')->fetchColumn(), 'Ignored topics must not touch mqtt_metrics');

    // 2. Empty UID tap must return invalid without writing to unknown_cards/mqtt_metrics or publishing
    $resEmpty = routeWebhookMessage($db, MQTT_TOPIC_PREFIX . '/tap', ['device_id' => 'esp8266-1', 'uid' => '   ', 'req_id' => 5], 30, $publisher);
    assertSame(false, $resEmpty['success'] ?? null, 'Empty UID tap must return success=false');
    assertSame('invalid', $resEmpty['status'] ?? null, 'Empty UID tap must return status=invalid');
    assertSame('UID kosong', $resEmpty['message'] ?? null, 'Empty UID tap must return UID kosong message');
    assertSame(0, $publishCalls, 'Empty UID tap must not publish');
    assertSame(0, (int)$db->query('SELECT COUNT(*) FROM unknown_cards')->fetchColumn(), 'Empty UID tap must not insert into unknown_cards');
    assertSame(0, (int)$db->query('SELECT COUNT(*) FROM mqtt_metrics')->fetchColumn(), 'Empty UID tap must not insert into mqtt_metrics');

    // 3. Allowlisted tap and metrics/rtt topics still route normally
    $resTap = routeWebhookMessage($db, MQTT_TOPIC_PREFIX . '/tap', ['device_id' => 'esp8266-1', 'uid' => 'ABCD1234', 'req_id' => 9], 55, $publisher);
    assertSame('unknown', $resTap['status'] ?? null, 'Allowlisted tap topic must route to processMqttTap');
    assertSame(2, $publishCalls, 'Allowlisted tap must publish response and live');

    $resRtt = routeWebhookMessage($db, MQTT_TOPIC_PREFIX . '/metrics/rtt', ['device_id' => 'esp8266-1', 'req_id' => 9, 'rtt_ms' => 112], 42, $publisher);
    assertSame('rtt', $resRtt['type'] ?? null, 'Allowlisted metrics/rtt topic must route to processMqttRtt');
    assertSame(true, $resRtt['updated'] ?? null, 'Allowlisted metrics/rtt must update metric row');
    assertSame(112, (int)$db->query('SELECT esp_rtt_ms FROM mqtt_metrics WHERE req_id = 9 LIMIT 1')->fetchColumn(), 'Routed RTT must persist esp_rtt_ms');
}

function test_sanitize_metrics_csv_cell_prevents_formula_injection(): void
{
    assertSame("'=CMD()", sanitizeMetricsCsvCell('=CMD()'), 'Leading = must be prefixed with single quote');
    assertSame("'+1+1", sanitizeMetricsCsvCell('+1+1'), 'Leading + must be prefixed with single quote');
    assertSame("'-2+3", sanitizeMetricsCsvCell('-2+3'), 'Leading - must be prefixed with single quote');
    assertSame("'@SUM(A1)", sanitizeMetricsCsvCell('@SUM(A1)'), 'Leading @ must be prefixed with single quote');
    assertSame("'\tmalicious", sanitizeMetricsCsvCell("\tmalicious"), 'Leading tab must be prefixed with single quote');
    assertSame("'\rmalicious", sanitizeMetricsCsvCell("\rmalicious"), 'Leading CR must be prefixed with single quote');
    assertSame('esp8266-1', sanitizeMetricsCsvCell('esp8266-1'), 'Normal text must remain unchanged');
    assertSame('', sanitizeMetricsCsvCell(''), 'Empty string must stay empty');
    assertSame('', sanitizeMetricsCsvCell(null), 'Null must become empty string');
}

$tests = [
    'test_webhook_secret_rejects_missing_or_wrong_secret',
    'test_envelope_parses_emqx_stringified_payload_and_raw_object_and_rejects_bad_json',
    'test_unknown_uid_inserts_unknown_cards_and_publishes_unknown_response_and_live',
    'test_non_committee_rejected_when_event_is_committee_only',
    'test_valid_committee_tap_registers_attendance_records_metric_and_publishes_two_topics',
    'test_duplicate_tap_returns_already_attended_without_error',
    'test_nonaktif_session_marks_tap_as_telat_1',
    'test_rtt_message_updates_existing_metric_row',
    'test_fetch_mqtt_metrics_summary_aggregates_accurately',
    'test_metrics_row_exists_before_response_publish_eliminating_rtt_race',
    'test_route_webhook_ignores_non_allowlisted_topics_and_rejects_empty_uid',
    'test_sanitize_metrics_csv_cell_prevents_formula_injection',
];

foreach ($tests as $testFn) {
    $testFn();
    echo "[PASS] {$testFn}\n";
}

echo "All " . count($tests) . " tests passed.\n";
