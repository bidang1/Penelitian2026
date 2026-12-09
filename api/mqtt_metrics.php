<?php
// Benchmark telemetry API for MQTT latency, payload size, and ESP8266 heap/RSSI metrics

require_once __DIR__ . '/../config.php';

/**
 * Prefix spreadsheet formula characters in exported CSV text cells.
 */
function sanitizeMetricsCsvCell($value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $str = (string)$value;
    if (isset($str[0]) && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
}

/**
 * Fetch aggregated MQTT benchmark summary statistics and latest raw metric rows.
 */
function fetchMqttMetricsSummary(PDO $db, int $limit = 50): array
{
    $clampedLimit = max(1, min(500, $limit));

    $agg = $db->query('
        SELECT
            COUNT(*) AS total_count,
            AVG(esp_rtt_ms) AS avg_rtt_ms,
            MIN(esp_rtt_ms) AS min_rtt_ms,
            MAX(esp_rtt_ms) AS max_rtt_ms,
            AVG(server_process_ms) AS avg_server_ms,
            AVG(emqx_publish_ms) AS avg_publish_ms,
            AVG(payload_bytes) AS avg_payload_bytes,
            AVG(esp_free_heap) AS avg_heap
        FROM mqtt_metrics
    ')->fetch(PDO::FETCH_ASSOC) ?: [];

    $stmt = $db->prepare('
        SELECT
            id, req_id, device_id, uid, tap_status, qos, payload_bytes,
            server_process_ms, emqx_publish_ms, esp_rtt_ms, esp_free_heap,
            esp_rssi, created_at
        FROM mqtt_metrics
        ORDER BY id DESC
        LIMIT ?
    ');
    $stmt->bindValue(1, $clampedLimit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [
        'summary' => [
            'count'             => (int)($agg['total_count'] ?? 0),
            'avg_rtt_ms'        => isset($agg['avg_rtt_ms']) && $agg['avg_rtt_ms'] !== null ? round((float)$agg['avg_rtt_ms'], 2) : null,
            'min_rtt_ms'        => isset($agg['min_rtt_ms']) && $agg['min_rtt_ms'] !== null ? (int)$agg['min_rtt_ms'] : null,
            'max_rtt_ms'        => isset($agg['max_rtt_ms']) && $agg['max_rtt_ms'] !== null ? (int)$agg['max_rtt_ms'] : null,
            'avg_server_ms'     => isset($agg['avg_server_ms']) && $agg['avg_server_ms'] !== null ? round((float)$agg['avg_server_ms'], 2) : 0.0,
            'avg_publish_ms'    => isset($agg['avg_publish_ms']) && $agg['avg_publish_ms'] !== null ? round((float)$agg['avg_publish_ms'], 2) : 0.0,
            'avg_payload_bytes' => isset($agg['avg_payload_bytes']) && $agg['avg_payload_bytes'] !== null ? round((float)$agg['avg_payload_bytes'], 2) : 0.0,
            'avg_heap'          => isset($agg['avg_heap']) && $agg['avg_heap'] !== null ? round((float)$agg['avg_heap'], 2) : null,
        ],
        'data' => $rows,
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    setCorsHeaders();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        checkApiAuth();
        $db = getDB();

        if (($_GET['format'] ?? '') === 'csv') {
            $rows = $db->query('
                SELECT
                    id, req_id, device_id, uid, tap_status, qos, payload_bytes,
                    server_process_ms, emqx_publish_ms, esp_rtt_ms, esp_free_heap,
                    esp_rssi, created_at
                FROM mqtt_metrics
                ORDER BY id DESC
            ')->fetchAll(PDO::FETCH_ASSOC);

            $filename = 'mqtt_benchmark_' . date('Ymd_His') . '.csv';
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');

            echo "\xEF\xBB\xBF";
            $out = fopen('php://output', 'w');
            if ($out !== false) {
                fputcsv($out, [
                    'ID',
                    'Req ID',
                    'Device ID',
                    'UID',
                    'Status',
                    'QoS',
                    'Payload (Bytes)',
                    'Server Process (ms)',
                    'EMQX Publish (ms)',
                    'ESP RTT (ms)',
                    'ESP Free Heap (Bytes)',
                    'ESP RSSI (dBm)',
                    'Created At',
                ], ',', '"', '');

                foreach ($rows as $r) {
                    fputcsv($out, [
                        $r['id'],
                        $r['req_id'],
                        sanitizeMetricsCsvCell($r['device_id'] ?? ''),
                        sanitizeMetricsCsvCell($r['uid'] ?? ''),
                        sanitizeMetricsCsvCell($r['tap_status'] ?? ''),
                        $r['qos'],
                        $r['payload_bytes'],
                        $r['server_process_ms'],
                        $r['emqx_publish_ms'],
                        $r['esp_rtt_ms'] ?? '',
                        $r['esp_free_heap'] ?? '',
                        $r['esp_rssi'] ?? '',
                        sanitizeMetricsCsvCell($r['created_at'] ?? ''),
                    ], ',', '"', '');
                }
                fclose($out);
            }
            exit;
        }

        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
        sendJSON(['success' => true] + fetchMqttMetricsSummary($db, $limit));
    }

    if ($method === 'DELETE') {
        checkApiAuth();
        $db = getDB();
        $db->exec('DELETE FROM mqtt_metrics');
        sendJSON([
            'success' => true,
            'message' => 'Log metrik uji MQTT berhasil direset',
        ]);
    }

    sendJSON(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
}
