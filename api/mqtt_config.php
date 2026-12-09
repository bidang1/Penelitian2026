<?php
// Authenticated API endpoint returning non-privileged browser MQTT-over-WSS settings

require_once __DIR__ . '/../config.php';

/**
 * Build the browser-safe MQTT WebSocket configuration payload.
 * Never exposes EMQX_API_KEY, EMQX_API_SECRET, or EMQX_WEBHOOK_SECRET.
 */
function buildBrowserMqttConfig(): array
{
    $host        = defined('EMQX_HOST') ? (string)EMQX_HOST : '';
    $wsPort      = defined('EMQX_WS_PORT') ? (int)EMQX_WS_PORT : 8084;
    $username    = defined('EMQX_WEB_USER') ? (string)EMQX_WEB_USER : '';
    $password    = defined('EMQX_WEB_PASS') ? (string)EMQX_WEB_PASS : '';
    $topicPrefix = defined('MQTT_TOPIC_PREFIX') ? (string)MQTT_TOPIC_PREFIX : 'himatif/presensi';

    $enabled = ($host !== '' && $username !== '' && $password !== '');

    return [
        'success'      => true,
        'enabled'      => $enabled,
        'host'         => $host,
        'ws_port'      => $wsPort,
        'username'     => $username,
        'password'     => $password,
        'topic_prefix' => $topicPrefix,
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    setCorsHeaders();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        checkApiAuth();
        sendJSON(buildBrowserMqttConfig());
    }

    sendJSON(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
}
