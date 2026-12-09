<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// Ensure credential-missing branch is deterministic even if a local .env exists
if (!defined('EMQX_API_KEY')) {
    define('EMQX_API_KEY', '');
}
if (!defined('EMQX_API_SECRET')) {
    define('EMQX_API_SECRET', '');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/mqtt_helper.php';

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

function test_build_publish_request_formats_json_payload_and_bytes(): void
{
    $payloadArr = [
        'req_id' => 42,
        'status' => 'hadir',
        'nama'   => 'Budi Santoso / Sesi 1',
    ];
    $expectedPayloadJson = json_encode($payloadArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $req = emqxBuildPublishRequest('himatif/presensi/esp-01/resp', $payloadArr, 1, false);

    assertSame(rtrim(EMQX_API_URL, '/') . '/publish', $req['url'], 'Publish URL should target /publish');
    assertSame(strlen($expectedPayloadJson), $req['payload_bytes'], 'payload_bytes should match UTF-8 byte length of payload');

    $decodedBody = json_decode($req['body'], true);
    assertTrue(is_array($decodedBody), 'Request body must be valid JSON');
    assertSame('himatif/presensi/esp-01/resp', $decodedBody['topic'], 'Topic should match');
    assertSame($expectedPayloadJson, $decodedBody['payload'], 'Payload should be JSON string');
    assertSame(1, $decodedBody['qos'], 'QoS should match');
    assertSame(false, $decodedBody['retain'], 'Retain should match');

    // QoS clamping and string payload pass-through
    $reqClamped = emqxBuildPublishRequest('himatif/presensi/state', 'online', 5, true);
    $decodedClamped = json_decode($reqClamped['body'], true);
    assertSame(2, $decodedClamped['qos'], 'QoS > 2 should be clamped to 2');
    assertSame(true, $decodedClamped['retain'], 'Retain true should be preserved');
    assertSame('online', $decodedClamped['payload'], 'String payload should pass through directly');
    assertSame(6, $reqClamped['payload_bytes'], 'String payload bytes should match strlen');

    $reqNegQos = emqxBuildPublishRequest('himatif/presensi/state', 'offline', -1, false);
    $decodedNeg = json_decode($reqNegQos['body'], true);
    assertSame(0, $decodedNeg['qos'], 'QoS < 0 should be clamped to 0');
}

function test_publish_treats_200_and_202_as_ok(): void
{
    $captured = [];
    $transport200 = function (string $url, string $body) use (&$captured): array {
        $captured[] = ['url' => $url, 'body' => $body];
        return [
            'http_code' => 200,
            'body'      => '{"id":"msg_1"}',
            'error'     => null,
        ];
    };

    $res200 = emqxPublish('himatif/presensi/esp-01/resp', ['ok' => true], 1, false, $transport200);
    assertTrue($res200['ok'] === true, 'HTTP 200 must return ok=true');
    assertSame(200, $res200['http_code'], 'HTTP code 200 should be returned');
    assertSame(null, $res200['error'], 'HTTP 200 should have null error');
    assertTrue($res200['publish_ms'] >= 0.0, 'publish_ms should be non-negative');
    assertTrue($res200['payload_bytes'] > 0, 'payload_bytes should be positive');
    assertSame(1, count($captured), 'Transport should be called once');

    $transport202 = function (string $url, string $body): array {
        return [
            'http_code' => 202,
            'body'      => '{"reason_code":16,"message":"no_matching_subscribers"}',
            'error'     => null,
        ];
    };

    $res202 = emqxPublish('himatif/presensi/esp-01/resp', ['ok' => true], 1, false, $transport202);
    assertTrue($res202['ok'] === true, 'HTTP 202 Accepted (no_matching_subscribers) MUST return ok=true');
    assertSame(202, $res202['http_code'], 'HTTP code 202 should be returned');
    assertSame(null, $res202['error'], 'HTTP 202 should have null error');
}

function test_publish_handles_missing_credentials_and_http_error_gracefully(): void
{
    // 1. Missing credentials with null transport
    $resMissing = emqxPublish('himatif/presensi/test', ['ping' => 1], 1, false, null);
    assertTrue($resMissing['ok'] === false, 'Missing credentials must return ok=false');
    assertSame(0, $resMissing['http_code'], 'Missing credentials must return http_code=0');
    assertSame('EMQX API credentials not configured', $resMissing['error'], 'Error message must match');

    // 2. HTTP 500 from broker
    $transport500 = function (string $url, string $body): array {
        return [
            'http_code' => 500,
            'body'      => 'Internal Server Error',
            'error'     => null,
        ];
    };
    $res500 = emqxPublish('himatif/presensi/test', ['ping' => 1], 1, false, $transport500);
    assertTrue($res500['ok'] === false, 'HTTP 500 must return ok=false');
    assertSame(500, $res500['http_code'], 'HTTP 500 must return http_code=500');
    assertTrue(!empty($res500['error']), 'HTTP 500 must provide non-empty error message');

    // 3. Transport/cURL error
    $transportErr = function (string $url, string $body): array {
        return [
            'http_code' => 0,
            'body'      => '',
            'error'     => 'cURL error: Operation timed out',
        ];
    };
    $resErr = emqxPublish('himatif/presensi/test', ['ping' => 1], 1, false, $transportErr);
    assertTrue($resErr['ok'] === false, 'Transport error must return ok=false');
    assertSame(0, $resErr['http_code'], 'Transport error must return http_code=0');
    assertSame('cURL error: Operation timed out', $resErr['error'], 'Transport error message should propagate');

    // 4. Transport throwing an exception must still not escape emqxPublish
    $transportThrows = function (string $url, string $body): array {
        throw new RuntimeException('Simulated socket exception');
    };
    $resEx = emqxPublish('himatif/presensi/test', ['ping' => 1], 1, false, $transportThrows);
    assertTrue($resEx['ok'] === false, 'Exception inside transport must return ok=false');
    assertSame(0, $resEx['http_code'], 'Exception inside transport must return http_code=0');
    assertSame('Simulated socket exception', $resEx['error'], 'Exception message should be captured in error');
}

function test_session_state_defaults_and_persistence(): void
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $pdo->exec('
        CREATE TABLE app_settings (
            setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
    ');

    // Default when table is empty
    $default = getActiveSessionState($pdo);
    assertSame([
        'id'     => 'sesi_1',
        'name'   => 'Sesi 1 (Datang / Pagi)',
        'status' => 'aktif',
    ], $default, 'Empty app_settings should return default active session');

    // Save first state
    $saved1 = saveActiveSessionState($pdo, 'sesi_2', 'Sesi 2 (Ishoma)', 'nonaktif');
    assertSame([
        'id'     => 'sesi_2',
        'name'   => 'Sesi 2 (Ishoma)',
        'status' => 'nonaktif',
    ], $saved1, 'saveActiveSessionState should return saved state');
    assertSame($saved1, getActiveSessionState($pdo), 'getActiveSessionState should read back persisted state');

    // Upsert / overwrite existing state + normalize empty id and invalid status
    $saved2 = saveActiveSessionState($pdo, '  ', 'Sesi Custom', 'unknown_status');
    assertSame([
        'id'     => 'sesi_1',
        'name'   => 'Sesi Custom',
        'status' => 'aktif',
    ], $saved2, 'Empty id should fallback to sesi_1 and non-nonaktif status should normalize to aktif');
    assertSame($saved2, getActiveSessionState($pdo), 'Upsert should update existing active_session row');
}

$tests = [
    'test_build_publish_request_formats_json_payload_and_bytes',
    'test_publish_treats_200_and_202_as_ok',
    'test_publish_handles_missing_credentials_and_http_error_gracefully',
    'test_session_state_defaults_and_persistence',
];

foreach ($tests as $testFn) {
    $testFn();
    echo "[PASS] {$testFn}\n";
}

echo "All " . count($tests) . " tests passed.\n";
