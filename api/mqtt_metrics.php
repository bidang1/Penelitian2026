<?php
// API metrik penelitian & ekspor dataset 15 kolom standar AGENTS.md §6
// Mendukung:
//   - GET                : ringkasan statistik deskriptif (mean, median, stddev, min, max, P95) & sampel terbaru
//   - GET ?format=csv    : unduh CSV 15 kolom standar AGENTS.md
//   - POST (record_t4)   : catat timestamp_dashboard_visible (t4) dari browser dashboard
//   - POST (set_test_id) : atur label batch pengujian aktif (test_id)
//   - DELETE             : reset log pengujian (semua atau per test_id)

require_once __DIR__ . '/../config.php';

/**
 * Hitung statistik deskriptif lengkap (mean, median, stddev, min, max, P95).
 */
function computeDescriptiveStats(array $values): array
{
    $clean = [];
    foreach ($values as $v) {
        if ($v !== null && is_numeric($v)) {
            $clean[] = (float)$v;
        }
    }
    $n = count($clean);
    if ($n === 0) {
        return [
            'count'  => 0,
            'mean'   => null,
            'median' => null,
            'stddev' => null,
            'min'    => null,
            'max'    => null,
            'p95'    => null,
        ];
    }

    sort($clean, SORT_NUMERIC);
    $sum  = array_sum($clean);
    $mean = $sum / $n;

    $mid = intdiv($n, 2);
    $median = ($n % 2 === 1)
        ? $clean[$mid]
        : (($clean[$mid - 1] + $clean[$mid]) / 2.0);

    // Sample standard deviation (n-1) jika n > 1, 0 jika n == 1
    $variance = 0.0;
    if ($n > 1) {
        foreach ($clean as $x) {
            $variance += ($x - $mean) * ($x - $mean);
        }
        $variance /= ($n - 1);
    }
    $stddev = sqrt($variance);

    // P95 (linear interpolation / nearest-rank)
    $p95Idx = (int)ceil(0.95 * $n) - 1;
    $p95Idx = max(0, min($n - 1, $p95Idx));
    $p95    = $clean[$p95Idx];

    return [
        'count'  => $n,
        'mean'   => round($mean, 2),
        'median' => round($median, 2),
        'stddev' => round($stddev, 2),
        'min'    => round($clean[0], 2),
        'max'    => round($clean[$n - 1], 2),
        'p95'    => round($p95, 2),
    ];
}

/**
 * Normalisasi & validasi timestamp epoch ms (2020-2050).
 */
function normalizeMetricEpochMs($val): int
{
    if ($val !== null && $val !== '' && is_numeric($val)) {
        $num = (int)$val;
        if ($num > 0 && $num < 100000000000) {
            $num *= 1000;
        }
        if ($num >= 1577836800000 && $num <= 2524608000000) {
            return $num;
        }
    }
    return nowEpochMs();
}

/**
 * Lindungi sel CSV dari formula injection (=, +, -, @, tab, CR).
 */
function sanitizeCsvCell($val): string
{
    $str = (string)($val ?? '');
    if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
        return "'" . $str;
    }
    return $str;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    setCorsHeaders();
    $db     = getDB();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // --- GET: Ringkasan statistik atau export CSV 15 kolom standar AGENTS.md ---
    if ($method === 'GET') {
        checkApiAuth();

        $testId = trim((string)($_GET['test_id'] ?? ''));
        $format = strtolower(trim((string)($_GET['format'] ?? 'json')));

        $where  = '';
        $params = [];
        if ($testId !== '' && strtolower($testId) !== 'all') {
            $where    = 'WHERE test_id = ?';
            $params[] = $testId;
        }

        // Export CSV tepat 15 kolom standar AGENTS.md §6
        if ($format === 'csv') {
            $stmt = $db->prepare("
                SELECT
                    test_id,
                    system_type,
                    transaction_id,
                    card_uid,
                    timestamp_tap,
                    timestamp_publish_or_request,
                    timestamp_broker_or_service_receive,
                    timestamp_database_commit,
                    timestamp_dashboard_visible,
                    transaction_status,
                    database_record_count,
                    duplicate_flag,
                    payload_bytes,
                    network_bytes,
                    notes_or_error_code
                FROM mqtt_experiment_logs
                $where
                ORDER BY id ASC
            ");
            $stmt->execute($params);
            $rows = $stmt->fetchAll();

            $suffix   = $testId !== '' ? ('_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $testId)) : '';
            $filename = 'dataset_mqtt_emqx' . $suffix . '_' . date('Ymd_His') . '.csv';

            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Cache-Control: no-cache, no-store, must-revalidate');

            $out = fopen('php://output', 'w');
            // UTF-8 BOM agar Excel membaca karakter dengan benar
            fwrite($out, "\xEF\xBB\xBF");

            $headers = [
                'test_id',
                'system_type',
                'transaction_id',
                'card_uid',
                'timestamp_tap',
                'timestamp_publish_or_request',
                'timestamp_broker_or_service_receive',
                'timestamp_database_commit',
                'timestamp_dashboard_visible',
                'transaction_status',
                'database_record_count',
                'duplicate_flag',
                'payload_bytes',
                'network_bytes',
                'notes_or_error_code',
            ];
            fputcsv($out, $headers);

            foreach ($rows as $r) {
                fputcsv($out, [
                    sanitizeCsvCell($r['test_id']),
                    sanitizeCsvCell($r['system_type']),
                    sanitizeCsvCell($r['transaction_id']),
                    sanitizeCsvCell($r['card_uid']),
                    $r['timestamp_tap'] ?? '',
                    $r['timestamp_publish_or_request'] ?? '',
                    $r['timestamp_broker_or_service_receive'] ?? '',
                    $r['timestamp_database_commit'] ?? '',
                    $r['timestamp_dashboard_visible'] ?? '',
                    sanitizeCsvCell($r['transaction_status']),
                    (int)$r['database_record_count'],
                    (int)$r['duplicate_flag'],
                    (int)$r['payload_bytes'],
                    (int)$r['network_bytes'],
                    sanitizeCsvCell($r['notes_or_error_code']),
                ]);
            }

            fclose($out);
            exit;
        }

        // Default JSON: Hitung seluruh metrik evaluasi utama AGENTS.md §3
        $stmt = $db->prepare("
            SELECT *
            FROM mqtt_experiment_logs
            $where
            ORDER BY id DESC
        ");
        $stmt->execute($params);
        $allRows = $stmt->fetchAll();

        $totalSamples         = count($allRows);
        $successCount         = 0;
        $consistentCount      = 0;
        $mqttDuplicateMsgs    = 0;
        $dbDuplicateRecords   = 0;
        $totalPayloadBytes    = 0;
        $totalNetworkBytes    = 0;
        $successPayloadBytes  = 0;
        $successNetworkBytes  = 0;

        $e2eLatencies    = []; // t4 - t0
        $dbLatencies     = []; // t3 - t0
        $serverTimes     = [];
        $espRtts         = [];
        $espHeaps        = [];

        foreach ($allRows as $r) {
            $status = (string)$r['transaction_status'];
            $dbCnt  = (int)$r['database_record_count'];
            $dupFlg = (int)$r['duplicate_flag'];
            $pBytes = (int)$r['payload_bytes'];
            $nBytes = (int)$r['network_bytes'];

            $totalPayloadBytes += $pBytes;
            $totalNetworkBytes += $nBytes;

            // Transaksi valid & berhasil diproses sesuai aturan (registered / already_attended / unknown / not_allowed tanpa error DB)
            // Khusus untuk Transmission Success Rate: transaksi diterima, divalidasi, dan tersimpan di DB sesuai aturan (tidak error)
            $isTxSuccess = ($status !== 'error' && $status !== 'pending');
            if ($status === 'registered') {
                $isTxSuccess = ($dbCnt === 1);
            }
            if ($isTxSuccess) {
                $successCount++;
                $successPayloadBytes += $pBytes;
                $successNetworkBytes += $nBytes;
            }

            // Data Consistency: jumlah record di DB sesuai ekspektasi aturan
            // registered -> 1, already_attended -> 1, unknown/not_allowed -> 0
            $expectedDbCount = in_array($status, ['registered', 'already_attended'], true) ? 1 : 0;
            if ($status !== 'error' && $status !== 'pending' && $dbCnt === $expectedDbCount) {
                $consistentCount++;
            }

            if ($dupFlg === 1) {
                $mqttDuplicateMsgs++;
            }
            if ($dbCnt > 1) {
                $dbDuplicateRecords++;
            }

            $t0 = $r['timestamp_tap'] !== null ? (int)$r['timestamp_tap'] : null;
            $t3 = $r['timestamp_database_commit'] !== null ? (int)$r['timestamp_database_commit'] : null;
            $t4 = $r['timestamp_dashboard_visible'] !== null ? (int)$r['timestamp_dashboard_visible'] : null;

            if ($t0 !== null && $t4 !== null && $t4 >= $t0 && ($t4 - $t0) < 300000) {
                $e2eLatencies[] = $t4 - $t0;
            }
            if ($t0 !== null && $t3 !== null && $t3 >= $t0 && ($t3 - $t0) < 300000) {
                $dbLatencies[] = $t3 - $t0;
            }
            if ($r['server_process_ms'] !== null) {
                $serverTimes[] = (float)$r['server_process_ms'];
            }
            if ($r['esp_rtt_ms'] !== null && (int)$r['esp_rtt_ms'] >= 0) {
                $espRtts[] = (int)$r['esp_rtt_ms'];
            }
            if ($r['esp_free_heap'] !== null && (int)$r['esp_free_heap'] > 0) {
                $espHeaps[] = (int)$r['esp_free_heap'];
            }
        }

        // Daftar test_id unik untuk filter UI
        $testIds = [];
        try {
            $testIds = $db->query("SELECT DISTINCT test_id FROM mqtt_experiment_logs ORDER BY test_id DESC")->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {}

        $activeTestId = getActiveTestId($db);
        if (!in_array($activeTestId, $testIds, true)) {
            array_unshift($testIds, $activeTestId);
        }

        sendJSON([
            'success'        => true,
            'active_test_id' => $activeTestId,
            'filter_test_id' => $testId !== '' ? $testId : 'all',
            'test_ids'       => $testIds,
            'summary'        => [
                'total_samples'                 => $totalSamples,
                'success_count'                 => $successCount,
                'transmission_success_rate_pct' => $totalSamples > 0 ? round(($successCount / $totalSamples) * 100, 2) : 0,
                'consistent_count'              => $consistentCount,
                'data_consistency_pct'          => $totalSamples > 0 ? round(($consistentCount / $totalSamples) * 100, 2) : 0,
                'mqtt_duplicate_messages'       => $mqttDuplicateMsgs,
                'db_duplicate_records'          => $dbDuplicateRecords,
                'e2e_latency_ms'                => computeDescriptiveStats($e2eLatencies),
                'db_latency_ms'                 => computeDescriptiveStats($dbLatencies),
                'server_process_ms'             => computeDescriptiveStats($serverTimes),
                'esp_rtt_ms'                    => computeDescriptiveStats($espRtts),
                'esp_free_heap_bytes'           => computeDescriptiveStats($espHeaps),
                'network_overhead'              => [
                    'total_payload_bytes'         => $totalPayloadBytes,
                    'avg_payload_bytes'           => $totalSamples > 0 ? round($totalPayloadBytes / $totalSamples, 2) : 0,
                    'avg_payload_per_success'     => $successCount > 0 ? round($successPayloadBytes / $successCount, 2) : 0,
                    'total_network_bytes'         => $totalNetworkBytes,
                    'avg_network_bytes'           => $totalSamples > 0 ? round($totalNetworkBytes / $totalSamples, 2) : 0,
                    'avg_network_per_success'     => $successCount > 0 ? round($successNetworkBytes / $successCount, 2) : 0,
                ],
            ],
            'recent' => array_slice($allRows, 0, 25),
        ]);
    }

    // --- POST: Catat t4 (timestamp_dashboard_visible) atau ubah active_test_id ---
    if ($method === 'POST' || $method === 'PUT') {
        checkApiAuth();
        $rawBody = file_get_contents('php://input');
        $body    = json_decode($rawBody !== false ? $rawBody : '', true) ?: [];
        $action  = strtolower(trim((string)($body['action'] ?? 'record_dashboard_visible')));

        if ($action === 'set_test_id') {
            $newTestId = setActiveTestId($db, (string)($body['test_id'] ?? ''));
            sendJSON([
                'success'        => true,
                'active_test_id' => $newTestId,
                'message'        => "Test ID aktif diatur ke {$newTestId}",
            ]);
        }

        if ($action === 'record_dashboard_visible') {
            $txId = preg_replace('/[^A-Za-z0-9._-]/', '', trim((string)($body['transaction_id'] ?? '')));
            $t4   = normalizeMetricEpochMs($body['timestamp_dashboard_visible'] ?? null);

            if ($txId === '') {
                sendJSON(['success' => false, 'message' => 'transaction_id tidak valid'], 400);
            }

            // Hanya isi t4 jika masih NULL (render pertama kali yang valid untuk T_E2E = t4 - t0)
            $stmt = $db->prepare("
                UPDATE mqtt_experiment_logs
                SET timestamp_dashboard_visible = ?
                WHERE transaction_id = ? AND timestamp_dashboard_visible IS NULL
            ");
            $stmt->execute([$t4, $txId]);

            // Ambil t0 untuk kembalikan kalkulasi T_E2E
            $rowStmt = $db->prepare("SELECT timestamp_tap, timestamp_dashboard_visible FROM mqtt_experiment_logs WHERE transaction_id = ? LIMIT 1");
            $rowStmt->execute([$txId]);
            $row = $rowStmt->fetch();

            $tE2eMs = null;
            if ($row && $row['timestamp_tap'] !== null && $row['timestamp_dashboard_visible'] !== null) {
                $tE2eMs = (int)$row['timestamp_dashboard_visible'] - (int)$row['timestamp_tap'];
            }

            sendJSON([
                'success'                     => true,
                'updated'                     => $stmt->rowCount() > 0,
                'transaction_id'              => $txId,
                'timestamp_dashboard_visible' => $row ? (int)$row['timestamp_dashboard_visible'] : $t4,
                't_e2e_ms'                    => $tE2eMs,
            ]);
        }

        sendJSON(['success' => false, 'message' => 'Action tidak didukung'], 400);
    }

    // --- DELETE: Reset log pengujian ---
    if ($method === 'DELETE') {
        checkApiAuth();
        $rawBody = file_get_contents('php://input');
        $body    = json_decode($rawBody !== false ? $rawBody : '', true) ?: [];
        $testId  = trim((string)($body['test_id'] ?? $_GET['test_id'] ?? ''));

        if ($testId !== '' && strtolower($testId) !== 'all') {
            $stmt = $db->prepare("DELETE FROM mqtt_experiment_logs WHERE test_id = ?");
            $stmt->execute([$testId]);
            sendJSON([
                'success' => true,
                'deleted' => $stmt->rowCount(),
                'message' => "Log metrik untuk Test ID '{$testId}' berhasil direset",
            ]);
        }

        $deleted = (int)$db->exec("DELETE FROM mqtt_experiment_logs");
        sendJSON([
            'success' => true,
            'deleted' => $deleted,
            'message' => 'Seluruh log metrik eksperimen MQTT berhasil direset',
        ]);
    }

    sendJSON(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
}
