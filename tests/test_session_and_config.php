<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// Define deterministic EMQX values including server-only secrets before loading config.php
if (!defined('EMQX_HOST')) {
    define('EMQX_HOST', 'broker.example.emqxsl.com');
}
if (!defined('EMQX_WS_PORT')) {
    define('EMQX_WS_PORT', 8084);
}
if (!defined('EMQX_WEB_USER')) {
    define('EMQX_WEB_USER', 'web_reader');
}
if (!defined('EMQX_WEB_PASS')) {
    define('EMQX_WEB_PASS', 'web_reader_pass');
}
if (!defined('MQTT_TOPIC_PREFIX')) {
    define('MQTT_TOPIC_PREFIX', 'himatif/presensi');
}
if (!defined('EMQX_API_KEY')) {
    define('EMQX_API_KEY', 'server_only_api_key_secret_123');
}
if (!defined('EMQX_API_SECRET')) {
    define('EMQX_API_SECRET', 'server_only_api_secret_456');
}
if (!defined('EMQX_WEBHOOK_SECRET')) {
    define('EMQX_WEBHOOK_SECRET', 'server_only_webhook_secret_789');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/mqtt_config.php';
require_once __DIR__ . '/../api/session.php';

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

function runPhpSnippet(string $code): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open([PHP_BINARY, '-r', $code], $descriptors, $pipes);
    assertTrue(is_resource($proc), 'Failed to spawn PHP subprocess');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    return ['code' => $exitCode, 'stdout' => (string)$stdout, 'stderr' => (string)$stderr];
}

function test_browser_mqtt_config_never_exposes_server_secrets(): void
{
    $cfg = buildBrowserMqttConfig();
    $json = json_encode($cfg);
    assertTrue(is_string($json) && $json !== '', 'Config must serialize to JSON');

    assertSame(true, $cfg['success'], 'success must be true');
    assertSame(true, $cfg['enabled'], 'enabled must be true when host, web user, and web pass are non-empty');
    assertSame(EMQX_HOST, $cfg['host'], 'host must match EMQX_HOST');
    assertSame((int)EMQX_WS_PORT, $cfg['ws_port'], 'ws_port must be int EMQX_WS_PORT');
    assertSame(EMQX_WEB_USER, $cfg['username'], 'username must match EMQX_WEB_USER');
    assertSame(EMQX_WEB_PASS, $cfg['password'], 'password must match EMQX_WEB_PASS');
    assertSame(MQTT_TOPIC_PREFIX, $cfg['topic_prefix'], 'topic_prefix must match MQTT_TOPIC_PREFIX');

    $forbiddenKeys = [
        'EMQX_API_KEY',
        'EMQX_API_SECRET',
        'EMQX_WEBHOOK_SECRET',
        'api_key',
        'api_secret',
        'webhook_secret',
    ];
    foreach ($forbiddenKeys as $key) {
        assertTrue(!array_key_exists($key, $cfg), "Config must never contain key {$key}");
        assertTrue(stripos($json, $key) === false, "JSON output must never contain key {$key}");
    }

    $forbiddenValues = [EMQX_API_KEY, EMQX_API_SECRET, EMQX_WEBHOOK_SECRET];
    foreach ($forbiddenValues as $secretVal) {
        assertTrue(strpos($json, $secretVal) === false, 'JSON output must never expose server secret value');
    }

    // Verify enabled becomes false when EMQX_WEB_USER or EMQX_WEB_PASS is empty
    $script = sprintf(
        'define("EMQX_HOST", "h"); define("EMQX_WS_PORT", 8084); define("EMQX_WEB_USER", ""); define("EMQX_WEB_PASS", ""); define("MQTT_TOPIC_PREFIX", "himatif/presensi"); require %s; echo json_encode(buildBrowserMqttConfig());',
        var_export(__DIR__ . '/../api/mqtt_config.php', true)
    );
    $res = runPhpSnippet($script);
    assertSame(0, $res['code'], 'Subprocess config check must exit cleanly: ' . $res['stderr']);
    $disabledCfg = json_decode($res['stdout'], true);
    assertTrue(is_array($disabledCfg), 'Subprocess config check must return valid JSON');
    assertSame(false, $disabledCfg['enabled'], 'enabled must be false when EMQX_WEB_USER/EMQX_WEB_PASS are empty');
}

function test_mqtt_config_and_session_enforce_auth(): void
{
    foreach (['api/mqtt_config.php', 'api/session.php'] as $relPath) {
        $targetFile = realpath(__DIR__ . '/../' . $relPath);
        assertTrue(is_string($targetFile) && $targetFile !== '', "Target file must exist: {$relPath}");
        $code = sprintf(
            '$_SERVER["SCRIPT_FILENAME"] = %s; $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REMOTE_ADDR"] = "203.0.113.10"; require %s;',
            var_export($targetFile, true),
            var_export($targetFile, true)
        );
        $res = runPhpSnippet($code);
        assertSame(0, $res['code'], "Unauthenticated request to {$relPath} should terminate cleanly via exit");
        $body = json_decode($res['stdout'], true);
        assertTrue(is_array($body), "Unauthenticated response from {$relPath} must be JSON");
        assertSame(false, $body['success'] ?? null, "{$relPath} must return success=false when unauthenticated");
        assertTrue(stripos((string)($body['message'] ?? ''), 'Unauthorized') !== false, "{$relPath} must return Unauthorized message");
    }
}

function test_session_validation_normalizes_invalid_values(): void
{
    $defaultCurrent = [
        'id'     => 'sesi_1',
        'name'   => 'Sesi 1 (Datang / Pagi)',
        'status' => 'aktif',
    ];

    // Valid sesi_1..3 with default name resolution
    assertSame([
        'id'     => 'sesi_1',
        'name'   => 'Sesi 1 (Datang / Pagi)',
        'status' => 'aktif',
    ], normalizeSessionPayload(['id' => 'sesi_1', 'status' => 'aktif'], $defaultCurrent), 'Valid sesi_1');

    assertSame([
        'id'     => 'sesi_2',
        'name'   => 'Sesi 2 (Setelah Ishoma / Siang)',
        'status' => 'aktif',
    ], normalizeSessionPayload(['id' => 'sesi_2'], $defaultCurrent), 'Valid sesi_2 resolves default name and preserves status');

    assertSame([
        'id'     => 'sesi_3',
        'name'   => 'Sesi 3 (Pulang / Penutupan)',
        'status' => 'nonaktif',
    ], normalizeSessionPayload(['id' => 'sesi_3', 'status' => 'nonaktif'], $defaultCurrent), 'Valid sesi_3 with nonaktif status');

    // Invalid session id falls back to current id (or sesi_1 if current invalid)
    $currentSesi2 = [
        'id'     => 'sesi_2',
        'name'   => 'Sesi 2 (Setelah Ishoma / Siang)',
        'status' => 'nonaktif',
    ];
    assertSame([
        'id'     => 'sesi_2',
        'name'   => 'Sesi 2 (Setelah Ishoma / Siang)',
        'status' => 'aktif',
    ], normalizeSessionPayload(['id' => 'sesi_99', 'status' => 'aktif'], $currentSesi2), 'Invalid id falls back to current id');

    assertSame([
        'id'     => 'sesi_1',
        'name'   => 'Sesi 1 (Datang / Pagi)',
        'status' => 'aktif',
    ], normalizeSessionPayload(['id' => 'bad_id'], []), 'Invalid id with empty current falls back to sesi_1');

    // Invalid status falls back to current status (or aktif if current invalid)
    assertSame([
        'id'     => 'sesi_2',
        'name'   => 'Sesi 2 (Setelah Ishoma / Siang)',
        'status' => 'nonaktif',
    ], normalizeSessionPayload(['status' => 'paused'], $currentSesi2), 'Invalid status falls back to current status');

    assertSame([
        'id'     => 'sesi_1',
        'name'   => 'Sesi 1 (Datang / Pagi)',
        'status' => 'aktif',
    ], normalizeSessionPayload(['status' => 'invalid'], []), 'Invalid status with empty current falls back to aktif');

    // Custom name resolution and preserving custom name on status-only toggle
    $custom = normalizeSessionPayload(
        ['id' => 'sesi_2', 'name' => 'Sesi Siang Khusus', 'status' => 'aktif'],
        $defaultCurrent
    );
    assertSame([
        'id'     => 'sesi_2',
        'name'   => 'Sesi Siang Khusus',
        'status' => 'aktif',
    ], $custom, 'Custom name should be preserved');

    $toggled = normalizeSessionPayload(['status' => 'nonaktif'], $custom);
    assertSame([
        'id'     => 'sesi_2',
        'name'   => 'Sesi Siang Khusus',
        'status' => 'nonaktif',
    ], $toggled, 'Status-only toggle should keep current custom name');

    // Switching session id without providing name resets to new session default name
    $switched = normalizeSessionPayload(['id' => 'sesi_3'], $custom);
    assertSame([
        'id'     => 'sesi_3',
        'name'   => 'Sesi 3 (Pulang / Penutupan)',
        'status' => 'aktif',
    ], $switched, 'Switching session id without name resolves to target session default name');
}

$tests = [
    'test_browser_mqtt_config_never_exposes_server_secrets',
    'test_mqtt_config_and_session_enforce_auth',
    'test_session_validation_normalizes_invalid_values',
];

foreach ($tests as $testFn) {
    $testFn();
    echo "[PASS] {$testFn}\n";
}

echo "All " . count($tests) . " tests passed.\n";
