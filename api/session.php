<?php
// API pengelolaan sesi presensi aktif dan sinkronisasi retained MQTT

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/mqtt_helper.php';

/**
 * Normalize and validate an incoming session update payload against current state.
 */
function normalizeSessionPayload(array $body, array $current): array
{
    $defaultNames = [
        'sesi_1' => 'Sesi 1 (Datang / Pagi)',
        'sesi_2' => 'Sesi 2 (Setelah Ishoma / Siang)',
        'sesi_3' => 'Sesi 3 (Pulang / Penutupan)',
    ];

    $currentId = trim((string)($current['id'] ?? 'sesi_1'));
    if (!isset($defaultNames[$currentId])) {
        $currentId = 'sesi_1';
    }

    $candidateId = trim((string)($body['id'] ?? ''));
    $id = isset($defaultNames[$candidateId]) ? $candidateId : $currentId;

    $currentStatus = strtolower(trim((string)($current['status'] ?? 'aktif')));
    if ($currentStatus !== 'aktif' && $currentStatus !== 'nonaktif') {
        $currentStatus = 'aktif';
    }

    $candidateStatus = strtolower(trim((string)($body['status'] ?? '')));
    $status = ($candidateStatus === 'aktif' || $candidateStatus === 'nonaktif')
        ? $candidateStatus
        : $currentStatus;

    if (array_key_exists('name', $body)) {
        $candidateName = strip_tags(trim((string)$body['name']));
        $name = ($candidateName !== '') ? $candidateName : $defaultNames[$id];
    } elseif ($id === $currentId) {
        $currentName = strip_tags(trim((string)($current['name'] ?? '')));
        $name = ($currentName !== '') ? $currentName : $defaultNames[$id];
    } else {
        $name = $defaultNames[$id];
    }

    return [
        'id'     => $id,
        'name'   => $name,
        'status' => $status,
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    setCorsHeaders();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        checkApiAuth();
        $state = getActiveSessionState(getDB());
        sendJSON(['success' => true, 'data' => $state]);
    }

    if ($method === 'PUT' || $method === 'POST') {
        checkApiAuth();
        $rawInput = file_get_contents('php://input');
        $body = json_decode($rawInput !== false ? $rawInput : '', true);
        if (!is_array($body)) {
            $body = [];
        }

        $db         = getDB();
        $current    = getActiveSessionState($db);
        $normalized = normalizeSessionPayload($body, $current);
        $saved      = saveActiveSessionState($db, $normalized['id'], $normalized['name'], $normalized['status']);

        $topicPrefix = defined('MQTT_TOPIC_PREFIX') ? (string)MQTT_TOPIC_PREFIX : 'himatif/presensi';
        $pub         = emqxPublish($topicPrefix . '/config/session', $saved, 1, true);

        sendJSON([
            'success'        => true,
            'data'           => $saved,
            'mqtt_published' => $pub['ok'],
            'mqtt_error'     => $pub['error'],
        ]);
    }

    sendJSON(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
}
