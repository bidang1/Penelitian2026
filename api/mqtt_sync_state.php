<?php
// API sinkronisasi state konfigurasi untuk Python MQTT Subscriber Connector
// Memungkinkan subscriber mempublikasikan retained message ke EMQX Public Broker
// setiap kali sesi aktif atau acara aktif berubah di MySQL (tanpa butuh EMQX Cloud REST API).

require_once __DIR__ . '/../config.php';
setCorsHeaders();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    sendJSON(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
}

if (!verifyMqttBridgeAccess()) {
    sendJSON(['success' => false, 'message' => 'Unauthorized: Kredensial bridge/admin diperlukan'], 401);
}

header('Cache-Control: no-cache, no-store, must-revalidate');

$db = getDB();
$activeSession = getActiveSessionState($db);
$activeTestId  = getActiveTestId($db);
$configVersion = getAppSetting($db, 'mqtt_config_version', '0');

$activeEvent = null;
try {
    $ev = $db->query("
        SELECT id, name, description, event_date,
               TIME_FORMAT(start_time, '%H:%i') AS start_time,
               TIME_FORMAT(end_time, '%H:%i') AS end_time,
               target_audience, is_active
        FROM events
        WHERE is_active = 1
        ORDER BY id DESC
        LIMIT 1
    ")->fetch();
    if ($ev) {
        $activeEvent = [
            'id'              => (int)$ev['id'],
            'name'            => $ev['name'],
            'description'     => $ev['description'] ?? '',
            'event_date'      => $ev['event_date'],
            'start_time'      => $ev['start_time'] ?: '08:00',
            'end_time'        => $ev['end_time'] ?: null,
            'target_audience' => $ev['target_audience'] ?: 'all',
            'is_active'       => 1,
        ];
    }
} catch (\Throwable $e) {}

sendJSON([
    'success'        => true,
    'config_version' => (string)$configVersion,
    'server_time_ms' => nowEpochMs(),
    'active_session' => $activeSession,
    'active_event'   => $activeEvent,
    'active_test_id' => $activeTestId,
]);
