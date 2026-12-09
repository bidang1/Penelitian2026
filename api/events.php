<?php
// API program kerja dan acara organisasi HIMA

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/mqtt_helper.php';

/**
 * Publish the currently active event (or empty fallback) as a retained MQTT config message.
 */
function publishCurrentActiveEvent(PDO $db, ?callable $transport = null): void
{
    try {
        $stmt = $db->query("
            SELECT id, name, event_date,
                   TIME_FORMAT(start_time, '%H:%i') AS start_time,
                   TIME_FORMAT(end_time, '%H:%i') AS end_time,
                   target_audience
            FROM events
            WHERE is_active = 1
            LIMIT 1
        ");
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        if ($row) {
            $payload = [
                'id'              => (int)$row['id'],
                'name'            => (string)($row['name'] ?? ''),
                'event_date'      => $row['event_date'] ?? null,
                'start_time'      => $row['start_time'] ?? null,
                'end_time'        => $row['end_time'] ?? null,
                'target_audience' => (string)($row['target_audience'] ?? 'all'),
            ];
        } else {
            $payload = [
                'id'              => 0,
                'name'            => '',
                'target_audience' => 'all',
            ];
        }

        emqxPublish(MQTT_TOPIC_PREFIX . '/config/event', $payload, 1, true, $transport);
    } catch (\Throwable $e) {
        // Never break event mutations if retained sync fails
    }
}

setCorsHeaders();

$db     = getDB();
$method = $_SERVER['REQUEST_METHOD'];

// --- GET: Ambil daftar program kerja / acara ---
if ($method === 'GET') {
    $events = [];
    try {
        $stmt = $db->query("
            SELECT e.id, e.name, e.description, e.event_date,
                   TIME_FORMAT(e.start_time, '%H:%i') AS start_time,
                   TIME_FORMAT(e.end_time, '%H:%i') AS end_time,
                   e.target_audience,
                   e.is_active, e.created_at,
                   COUNT(DISTINCT a.student_id) AS total_hadir,
                   (SELECT COUNT(*) FROM event_committees WHERE event_id = e.id) AS total_panitia
            FROM events e
            LEFT JOIN attendance a ON a.event_id = e.id
            GROUP BY e.id
            ORDER BY e.is_active DESC, e.event_date DESC, e.id DESC
        ");
        $events = $stmt->fetchAll();
    } catch (\Throwable $e) {
        // Coba auto-migrasi tabel jika tabel/kolom belum ada di server live
        try {
            ensureDatabaseTables($db);
            $stmt = $db->query("
                SELECT e.id, e.name, e.description, e.event_date,
                       TIME_FORMAT(e.start_time, '%H:%i') AS start_time,
                       TIME_FORMAT(e.end_time, '%H:%i') AS end_time,
                       e.target_audience,
                       e.is_active, e.created_at,
                       COUNT(DISTINCT a.student_id) AS total_hadir,
                       (SELECT COUNT(*) FROM event_committees WHERE event_id = e.id) AS total_panitia
                FROM events e
                LEFT JOIN attendance a ON a.event_id = e.id
                GROUP BY e.id
                ORDER BY e.is_active DESC, e.event_date DESC, e.id DESC
            ");
            $events = $stmt->fetchAll();
        } catch (\Throwable $e2) {
            // Fallback aman tanpa subquery event_committees dan target_audience
            try {
                $stmt = $db->query("
                    SELECT e.id, e.name, e.description, e.event_date,
                           '08:00' AS start_time,
                           NULL AS end_time,
                           'all' AS target_audience,
                           e.is_active, e.created_at,
                           COUNT(DISTINCT a.student_id) AS total_hadir,
                           0 AS total_panitia
                    FROM events e
                    LEFT JOIN attendance a ON a.event_id = e.id
                    GROUP BY e.id
                    ORDER BY e.is_active DESC, e.event_date DESC, e.id DESC
                ");
                $events = $stmt->fetchAll();
            } catch (\Throwable $e3) {
                $events = [];
            }
        }
    }

    // Cari acara yang sedang aktif
    $activeEvent = null;
    foreach ($events as $ev) {
        if (!empty($ev['is_active'])) {
            $activeEvent = $ev;
            break;
        }
    }

    sendJSON([
        'success'      => true,
        'active_event' => $activeEvent,
        'data'         => $events
    ]);
}

// --- POST: Tambah acara baru ---
if ($method === 'POST') {
    checkApiAuth();
    $body           = json_decode(file_get_contents('php://input'), true) ?: [];
    $name           = strip_tags(trim($body['name'] ?? ''));
    $description    = strip_tags(trim($body['description'] ?? ''));
    $eventDate      = trim($body['event_date'] ?? date('Y-m-d'));
    $startTime      = !empty($body['start_time']) ? trim($body['start_time']) : '08:00:00';
    $endTime        = !empty($body['end_time']) ? trim($body['end_time']) : null;
    $targetAudience = trim($body['target_audience'] ?? 'committee_only');
    if (!in_array($targetAudience, ['all', 'committee_only', 'bpi_bph'])) $targetAudience = 'committee_only';
    $isActive       = !empty($body['is_active']) ? 1 : 0;

    if ($startTime && strlen($startTime) === 5) $startTime .= ':00';
    if ($endTime && strlen($endTime) === 5) $endTime .= ':00';

    if (empty($name)) {
        sendJSON(['success' => false, 'message' => 'Nama program kerja / acara wajib diisi'], 400);
    }

    $db->beginTransaction();
    try {
        if ($isActive) {
            // Nonaktifkan acara lain jika acara ini dijadikan aktif
            $db->exec("UPDATE events SET is_active = 0");
        }

        try {
            $stmt = $db->prepare("INSERT INTO events (name, description, event_date, start_time, end_time, target_audience, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$name, $description, $eventDate, $startTime, $endTime, $targetAudience, $isActive]);
        } catch (\Throwable $e) {
            ensureDatabaseTables($db);
            try {
                $stmt = $db->prepare("INSERT INTO events (name, description, event_date, start_time, end_time, target_audience, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$name, $description, $eventDate, $startTime, $endTime, $targetAudience, $isActive]);
            } catch (\Throwable $e2) {
                $stmt = $db->prepare("INSERT INTO events (name, description, event_date, is_active) VALUES (?, ?, ?, ?)");
                $stmt->execute([$name, $description, $eventDate, $isActive]);
            }
        }

        $newId = (int)$db->lastInsertId();
        $db->commit();
        publishCurrentActiveEvent($db);

        sendJSON([
            'success' => true,
            'message' => 'Program kerja / acara berhasil dibuat',
            'id'      => $newId
        ]);
    } catch (\Throwable $err) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        sendJSON(['success' => false, 'message' => 'Gagal membuat program kerja: ' . $err->getMessage()], 500);
    }
}

// --- PUT: Update acara / set aktif ---
if ($method === 'PUT') {
    checkApiAuth();
    $body   = json_decode(file_get_contents('php://input'), true) ?: [];
    $id     = (int)($body['id'] ?? 0);
    $action = trim($body['action'] ?? '');

    if (!$id) {
        sendJSON(['success' => false, 'message' => 'ID acara tidak valid'], 400);
    }

    // Aksi khusus: jadikan acara aktif
    if ($action === 'set_active') {
        $db->beginTransaction();
        try {
            $db->exec("UPDATE events SET is_active = 0");
            $stmt = $db->prepare("UPDATE events SET is_active = 1 WHERE id = ?");
            $stmt->execute([$id]);
            $db->commit();
            publishCurrentActiveEvent($db);
            sendJSON(['success' => true, 'message' => 'Acara berhasil diaktifkan untuk presensi']);
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            sendJSON(['success' => false, 'message' => 'Gagal mengaktifkan acara'], 500);
        }
    }

    // Aksi khusus: nonaktifkan acara
    if ($action === 'set_inactive') {
        $stmt = $db->prepare("UPDATE events SET is_active = 0 WHERE id = ?");
        $stmt->execute([$id]);
        publishCurrentActiveEvent($db);

        sendJSON(['success' => true, 'message' => 'Acara berhasil dinonaktifkan']);
    }

    // Update detail acara
    $name           = strip_tags(trim($body['name'] ?? ''));
    $description    = strip_tags(trim($body['description'] ?? ''));
    $eventDate      = trim($body['event_date'] ?? date('Y-m-d'));
    $startTime      = !empty($body['start_time']) ? trim($body['start_time']) : '08:00:00';
    $endTime        = !empty($body['end_time']) ? trim($body['end_time']) : null;
    $targetAudience = trim($body['target_audience'] ?? 'all');
    if (!in_array($targetAudience, ['all', 'committee_only', 'bpi_bph'])) $targetAudience = 'all';
    $isActive       = !empty($body['is_active']) ? 1 : 0;

    if ($startTime && strlen($startTime) === 5) $startTime .= ':00';
    if ($endTime && strlen($endTime) === 5) $endTime .= ':00';

    if (empty($name)) {
        sendJSON(['success' => false, 'message' => 'Nama acara wajib diisi'], 400);
    }

    if ($isActive) {
        $db->exec("UPDATE events SET is_active = 0");
    }

    try {
        $stmt = $db->prepare("UPDATE events SET name = ?, description = ?, event_date = ?, start_time = ?, end_time = ?, target_audience = ?, is_active = ? WHERE id = ?");
        $stmt->execute([$name, $description, $eventDate, $startTime, $endTime, $targetAudience, $isActive, $id]);
    } catch (\Throwable $e) {
        ensureDatabaseTables($db);
        try {
            $stmt = $db->prepare("UPDATE events SET name = ?, description = ?, event_date = ?, start_time = ?, end_time = ?, target_audience = ?, is_active = ? WHERE id = ?");
            $stmt->execute([$name, $description, $eventDate, $startTime, $endTime, $targetAudience, $isActive, $id]);
        } catch (\Throwable $e2) {
            $stmt = $db->prepare("UPDATE events SET name = ?, description = ?, event_date = ?, is_active = ? WHERE id = ?");
            $stmt->execute([$name, $description, $eventDate, $isActive, $id]);
        }
    }

    publishCurrentActiveEvent($db);

    sendJSON(['success' => true, 'message' => 'Data acara berhasil diperbarui']);
}

// --- DELETE: Hapus acara ---
if ($method === 'DELETE') {
    checkApiAuth();
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $id   = (int)($body['id'] ?? 0);

    if (!$id) {
        sendJSON(['success' => false, 'message' => 'ID acara tidak valid'], 400);
    }

    // Cek apakah acara ini sedang aktif
    $check = $db->prepare("SELECT is_active FROM events WHERE id = ?");
    $check->execute([$id]);
    $event = $check->fetch();

    if ($event && $event['is_active'] == 1) {
        // Cari acara lain untuk dijadikan aktif sebelum dihapus
        $otherStmt = $db->prepare("SELECT id FROM events WHERE id != ? ORDER BY id DESC LIMIT 1");
        $otherStmt->execute([$id]);
        $other = $otherStmt->fetch();
        if ($other) {
            $db->prepare("UPDATE events SET is_active = 1 WHERE id = ?")->execute([$other['id']]);
        }
    }

    // Lepas relasi attendance agar data absensi tidak ikut terhapus (event_id jadi NULL)
    $db->prepare("UPDATE attendance SET event_id = NULL WHERE event_id = ?")->execute([$id]);

    $stmt = $db->prepare("DELETE FROM events WHERE id = ?");
    $stmt->execute([$id]);
    publishCurrentActiveEvent($db);

    sendJSON(['success' => true, 'message' => 'Acara berhasil dihapus']);
}

sendJSON(['success' => false, 'message' => 'Method tidak diizinkan'], 405);
