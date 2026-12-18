<?php
// API konfigurasi EMQX Public Broker untuk koneksi WebSocket (WSS/WS) browser dashboard
// Hanya mengembalikan parameter klien browser; TIDAK pernah membocorkan MQTT_BRIDGE_SECRET atau kredensial DB.

require_once __DIR__ . '/../config.php';
setCorsHeaders();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    sendJSON(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
}

checkApiAuth();
header('Cache-Control: no-cache, no-store, must-revalidate');

$db = getDB();
$host = defined('MQTT_BROKER_HOST') ? trim((string)MQTT_BROKER_HOST) : 'broker.emqx.io';
$enabled = ($host !== '');

sendJSON([
    'success'        => true,
    'enabled'        => $enabled,
    'broker_type'    => 'emqx_public_broker',
    'host'           => $host,
    'tcp_port'       => defined('MQTT_BROKER_PORT') ? (int)MQTT_BROKER_PORT : 1883,
    'tls_port'       => defined('MQTT_TLS_PORT') ? (int)MQTT_TLS_PORT : 8883,
    'ws_port'        => defined('MQTT_WS_PORT') ? (int)MQTT_WS_PORT : 8083,
    'wss_port'       => defined('MQTT_WSS_PORT') ? (int)MQTT_WSS_PORT : 8084,
    'use_wss'        => defined('MQTT_USE_WSS') ? (bool)MQTT_USE_WSS : true,
    'username'       => defined('MQTT_USERNAME') ? (string)MQTT_USERNAME : '',
    'password'       => defined('MQTT_PASSWORD') ? (string)MQTT_PASSWORD : '',
    'topic_prefix'   => defined('MQTT_TOPIC_PREFIX') ? (string)MQTT_TOPIC_PREFIX : 'himatif/presensi/2026',
    'qos'            => defined('MQTT_QOS') ? (int)MQTT_QOS : 1,
    'keepalive'      => defined('MQTT_KEEPALIVE') ? (int)MQTT_KEEPALIVE : 30,
    'clean_session'  => defined('MQTT_CLEAN_SESSION') ? (bool)MQTT_CLEAN_SESSION : true,
    'system_type'    => defined('MQTT_SYSTEM_TYPE') ? (string)MQTT_SYSTEM_TYPE : 'mqtt_emqx',
    'active_test_id' => getActiveTestId($db),
    'active_session' => getActiveSessionState($db),
]);
