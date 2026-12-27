<?php
// Database and application settings for local and Hostinger production environments.

if (file_exists(__DIR__ . '/.env')) {
    $envLines = file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($envLines as $line) {
        $line = trim($line);
        if (empty($line) || strpos($line, '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            list($envKey, $envVal) = explode('=', $line, 2);
            $envKey = trim($envKey);
            $envVal = trim($envVal, " \t\n\r\0\x0B\"'");
            putenv("$envKey=$envVal");
            $_ENV[$envKey] = $envVal;
            $_SERVER[$envKey] = $envVal;
        }
    }
}

$readEnv = function($key, $default = '') {
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') return $_ENV[$key];
    if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') return $_SERVER[$key];
    $val = getenv($key);
    return ($val !== false && $val !== '') ? $val : $default;
};

// Database settings (prioritizes .env, falls back to defaults)
define('DB_HOST', $readEnv('DB_HOST', 'localhost'));
define('DB_NAME', $readEnv('DB_NAME', 'presensi'));
define('DB_USER', $readEnv('DB_USER', 'root'));
define('DB_PASS', $readEnv('DB_PASS', ''));
define('DB_PORT', (int)$readEnv('DB_PORT', 3306));

// Application settings
define('APP_NAME', 'Sistem Presensi Mahasiswa');
define('APP_VERSION', '2.0.0-mqtt-emqx');

// Optional API key for IoT / Desktop direct requests
define('DEVICE_API_KEY', $readEnv('DEVICE_API_KEY', ''));

// --- EMQX Public Broker & MQTT Settings (Sistem B) ---
define('MQTT_BROKER_HOST', $readEnv('MQTT_BROKER_HOST', 'broker.emqx.io'));
define('MQTT_BROKER_PORT', (int)$readEnv('MQTT_BROKER_PORT', 1883));
define('MQTT_USE_TLS', filter_var($readEnv('MQTT_USE_TLS', 'false'), FILTER_VALIDATE_BOOLEAN));
define('MQTT_TLS_PORT', (int)$readEnv('MQTT_TLS_PORT', 8883));
define('MQTT_WS_PORT', (int)$readEnv('MQTT_WS_PORT', 8083));
define('MQTT_WSS_PORT', (int)$readEnv('MQTT_WSS_PORT', 8084));
define('MQTT_USE_WSS', filter_var($readEnv('MQTT_USE_WSS', 'true'), FILTER_VALIDATE_BOOLEAN));
define('MQTT_USERNAME', $readEnv('MQTT_USERNAME', ''));
define('MQTT_PASSWORD', $readEnv('MQTT_PASSWORD', ''));
define('MQTT_TOPIC_PREFIX', rtrim($readEnv('MQTT_TOPIC_PREFIX', 'himatif/presensi/2026'), '/'));
define('MQTT_QOS', max(0, min(1, (int)$readEnv('MQTT_QOS', 1))));
define('MQTT_KEEPALIVE', max(10, (int)$readEnv('MQTT_KEEPALIVE', 30)));
define('MQTT_CLEAN_SESSION', filter_var($readEnv('MQTT_CLEAN_SESSION', 'true'), FILTER_VALIDATE_BOOLEAN));
define('MQTT_BRIDGE_SECRET', $readEnv('MQTT_BRIDGE_SECRET', ''));
define('MQTT_SYSTEM_TYPE', $readEnv('MQTT_SYSTEM_TYPE', 'mqtt_emqx'));
define('MQTT_DEFAULT_TEST_ID', $readEnv('MQTT_DEFAULT_TEST_ID', 'EXP-MQTT-01'));

// --- Timezone ---
date_default_timezone_set('Asia/Jakarta');

// --- Security Response Headers ---
function setSecurityHeaders() {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}
setSecurityHeaders();

// PDO database connection with automatic table initialization
function getDB() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            // Synchronize MySQL timezone with Asia/Jakarta (UTC+7)
            $pdo->exec("SET time_zone = '+07:00'");

            // Auto-migrasi skema secara 100% otomatis saat membuka web, tanpa perlu phpMyAdmin
            static $tablesChecked = false;
            if (!$tablesChecked) {
                $tablesChecked = true;
                try {
                    $chkTable    = $pdo->query("SHOW TABLES LIKE 'event_committees'")->fetch();
                    $chkTelat    = $pdo->query("SHOW COLUMNS FROM `attendance` LIKE 'telat'")->fetch();
                    $chkTxId     = $pdo->query("SHOW COLUMNS FROM `attendance` LIKE 'transaction_id'")->fetch();
                    $chkAudience = $pdo->query("SHOW COLUMNS FROM `events` LIKE 'target_audience'")->fetch();
                    $chkCategory = $pdo->query("SHOW COLUMNS FROM `students` LIKE 'category'")->fetch();
                    $chkSettings = $pdo->query("SHOW TABLES LIKE 'app_settings'")->fetch();
                    $chkMetrics  = $pdo->query("SHOW TABLES LIKE 'mqtt_experiment_logs'")->fetch();

                    if (!$chkTable || !$chkTelat || !$chkTxId || !$chkAudience || !$chkCategory || !$chkSettings || !$chkMetrics || !empty($_GET['init_tables'])) {
                        ensureDatabaseTables($pdo);
                    }
                } catch (\Throwable $eChk) {
                    // Jika ada error pada SHOW COLUMNS (misal tabel belum ada sama sekali), otomatis jalankan migrasi
                    ensureDatabaseTables($pdo);
                }
            }
        } catch (PDOException $e) {
            // Jika access denied pada localhost (misal .env berisi kredensial Hostinger saat run lokal)
            if (($e->getCode() == 1045 || strpos($e->getMessage(), 'Access denied') !== false) && in_array(DB_HOST, ['localhost', '127.0.0.1'])) {
                try {
                    $localRoot = new PDO('mysql:host=localhost;port=3306;charset=utf8mb4', 'root', '', [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    ]);
                    $localRoot->exec("CREATE DATABASE IF NOT EXISTS `presensi` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                    $localDsn = 'mysql:host=localhost;port=3306;dbname=presensi;charset=utf8mb4';
                    $pdo = new PDO($localDsn, 'root', '', [
                        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES   => false,
                    ]);
                    $pdo->exec("SET time_zone = '+07:00'");
                    ensureDatabaseTables($pdo);
                    return $pdo;
                } catch (Exception $localEx) {
                    // Lanjut ke penanganan error default jika fallback lokal gagal
                }
            }

            // Jika database belum dibuat (error 1049: Unknown database), buat otomatis!
            if ($e->getCode() == 1049 || strpos($e->getMessage(), 'Unknown database') !== false) {
                try {
                    $rootDsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';charset=utf8mb4';
                    $rootPdo = new PDO($rootDsn, DB_USER, DB_PASS, [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
                    ]);
                    $rootPdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                    
                    // Konek kembali ke database yang baru saja dibuat
                    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
                    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES   => false,
                    ]);
                    $pdo->exec("SET time_zone = '+07:00'");
                    ensureDatabaseTables($pdo);
                    return $pdo;
                } catch (Exception $ex) {
                    // Fallback jika tidak punya akses create database
                }
            }

            // Catat error teknis ke log internal server
            error_log("Database connection failure: " . $e->getMessage());

            // Jika dipanggil dari API json, jangan bocorkan kredensial atau detail server
            if (strpos($_SERVER['REQUEST_URI'] ?? '', 'api/') !== false) {
                http_response_code(500);
                die(json_encode(['success' => false, 'message' => 'Gagal terhubung ke database. Silakan periksa konfigurasi server.']));
            }

            // Jika dipanggil dari halaman web, lempar pesan ramah pengguna
            throw new Exception("Gagal terhubung ke database MySQL. Silakan hubungi administrator.");
        }
    }
    return $pdo;
}

// Auto-create seluruh tabel (students, attendance, unknown_cards, admins) jika belum ada
function ensureDatabaseTables($pdo) {
    try {
        // 1. Tabel students
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `students` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `uid` VARCHAR(50) NOT NULL UNIQUE,
              `name` VARCHAR(100) NOT NULL,
              `nim` VARCHAR(20) DEFAULT NULL,
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        // 2. Tabel attendance
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `attendance` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `student_id` INT(11) NOT NULL,
              `uid` VARCHAR(50) NOT NULL,
              `tap_time` DATETIME NOT NULL,
              `tap_date` DATE NOT NULL,
              PRIMARY KEY (`id`),
              KEY `idx_student_date` (`student_id`, `tap_date`),
              KEY `idx_tap_date` (`tap_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        // 3. Tabel unknown_cards
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `unknown_cards` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `uid` VARCHAR(50) NOT NULL UNIQUE,
              `first_seen` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `last_seen` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              `tap_count` INT(11) NOT NULL DEFAULT 1,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        // 4. Tabel admins
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `admins` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `username` VARCHAR(50) NOT NULL UNIQUE,
              `password_hash` VARCHAR(255) NOT NULL,
              `name` VARCHAR(100) NOT NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        // 5. Tabel events (Program Kerja / Acara HIMA)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `events` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `name` VARCHAR(150) NOT NULL,
              `description` TEXT DEFAULT NULL,
              `event_date` DATE NOT NULL,
              `start_time` TIME NULL DEFAULT '08:00:00',
              `end_time` TIME NULL DEFAULT NULL,
              `is_active` TINYINT(1) NOT NULL DEFAULT 0,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        // Migration: tambahkan kolom event_id ke attendance jika belum ada
        try {
            $colCheck = $pdo->query("SHOW COLUMNS FROM `attendance` LIKE 'event_id'")->fetch();
            if (!$colCheck) {
                $pdo->exec("ALTER TABLE `attendance` ADD COLUMN `event_id` INT(11) NULL DEFAULT NULL AFTER `student_id`");
                $pdo->exec("ALTER TABLE `attendance` ADD KEY `idx_event_id` (`event_id`)");
            }
        } catch (\Throwable $e) {}

        try {
            $colSess = $pdo->query("SHOW COLUMNS FROM `attendance` LIKE 'session_id'")->fetch();
            if (!$colSess) {
                $pdo->exec("ALTER TABLE `attendance` ADD COLUMN `session_id` VARCHAR(30) DEFAULT 'sesi_1' AFTER `event_id`");
                $pdo->exec("ALTER TABLE `attendance` ADD COLUMN `session_name` VARCHAR(60) DEFAULT 'Sesi 1 (Datang)' AFTER `session_id`");
                $pdo->exec("ALTER TABLE `attendance` ADD KEY `idx_session_id` (`session_id`)");
            }
        } catch (\Throwable $e) {}

        try {
            $colTelat = $pdo->query("SHOW COLUMNS FROM `attendance` LIKE 'telat'")->fetch();
            if (!$colTelat) {
                $pdo->exec("ALTER TABLE `attendance` ADD COLUMN `telat` TINYINT(1) NOT NULL DEFAULT 0 AFTER `session_name`");
            }
        } catch (\Throwable $e) {}

        try {
            $idxCheck = $pdo->query("SHOW INDEX FROM `attendance` WHERE Key_name = 'uniq_student_event_date_session'")->fetch();
            if (!$idxCheck) {
                $pdo->exec("ALTER TABLE `attendance` ADD UNIQUE KEY `uniq_student_event_date_session` (`student_id`, `event_id`, `tap_date`, `session_id`)");
            }
        } catch (\Throwable $e) {}

        // Migration: tambahkan start_time & end_time ke events jika belum ada
        try {
            $colEventTime = $pdo->query("SHOW COLUMNS FROM `events` LIKE 'start_time'")->fetch();
            if (!$colEventTime) {
                $pdo->exec("ALTER TABLE `events` ADD COLUMN `start_time` TIME NULL DEFAULT '08:00:00' AFTER `event_date`, ADD COLUMN `end_time` TIME NULL DEFAULT NULL AFTER `start_time`");
            }
        } catch (\Throwable $e) {}

        // Migration: tambahkan target_audience ke events jika belum ada
        try {
            $colEventTarget = $pdo->query("SHOW COLUMNS FROM `events` LIKE 'target_audience'")->fetch();
            if (!$colEventTarget) {
                $pdo->exec("ALTER TABLE `events` ADD COLUMN `target_audience` ENUM('all', 'committee_only', 'bpi_bph') NOT NULL DEFAULT 'all' AFTER `end_time`");
            }
        } catch (\Throwable $e) {}

        // Migration: tambahkan category, division, position ke students jika belum ada
        try {
            $colCategory = $pdo->query("SHOW COLUMNS FROM `students` LIKE 'category'")->fetch();
            if (!$colCategory) {
                $pdo->exec("ALTER TABLE `students` ADD COLUMN `category` ENUM('BPI', 'BPH', 'Anggota') NOT NULL DEFAULT 'Anggota' AFTER `nim`, ADD COLUMN `division` VARCHAR(100) NULL DEFAULT NULL AFTER `category`, ADD COLUMN `position` VARCHAR(100) NULL DEFAULT NULL AFTER `division`, ADD KEY `idx_category` (`category`), ADD KEY `idx_division` (`division`)");
            }
        } catch (\Throwable $e) {}

        // Migration: buat tabel event_committees jika belum ada (tanpa foreign key ketat agar kompatibel di semua versi MySQL)
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `event_committees` (
                  `id` INT(11) NOT NULL AUTO_INCREMENT,
                  `event_id` INT(11) NOT NULL,
                  `student_id` INT(11) NOT NULL,
                  `role` VARCHAR(100) NOT NULL,
                  `division` VARCHAR(100) DEFAULT NULL,
                  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `uniq_event_student` (`event_id`, `student_id`),
                  KEY `idx_event_comm` (`event_id`),
                  KEY `idx_student_comm` (`student_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        } catch (\Throwable $e) {}

        // Migration: tambahkan kolom transaction_id (UNIQUE) ke attendance untuk idempotensi MQTT QoS 1
        try {
            $colTxId = $pdo->query("SHOW COLUMNS FROM `attendance` LIKE 'transaction_id'")->fetch();
            if (!$colTxId) {
                $pdo->exec("ALTER TABLE `attendance` ADD COLUMN `transaction_id` VARCHAR(64) NULL DEFAULT NULL AFTER `id`");
            }
            $idxTxId = $pdo->query("SHOW INDEX FROM `attendance` WHERE Key_name = 'uniq_attendance_tx_id'")->fetch();
            if (!$idxTxId) {
                $pdo->exec("ALTER TABLE `attendance` ADD UNIQUE KEY `uniq_attendance_tx_id` (`transaction_id`)");
            }
        } catch (\Throwable $e) {}

        // Migration: buat tabel app_settings (menyimpan sesi aktif, test_id aktif, config_version)
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `app_settings` (
                  `setting_key` VARCHAR(64) NOT NULL,
                  `setting_value` TEXT DEFAULT NULL,
                  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  PRIMARY KEY (`setting_key`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        } catch (\Throwable $e) {}

        // Migration: buat tabel mqtt_experiment_logs (15 kolom standar AGENTS.md + telemetri perangkat)
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `mqtt_experiment_logs` (
                  `id` INT(11) NOT NULL AUTO_INCREMENT,
                  `test_id` VARCHAR(64) NOT NULL DEFAULT 'EXP-MQTT-01',
                  `system_type` VARCHAR(32) NOT NULL DEFAULT 'mqtt_emqx',
                  `transaction_id` VARCHAR(64) NOT NULL,
                  `card_uid` VARCHAR(50) NOT NULL,
                  `timestamp_tap` BIGINT(20) NULL DEFAULT NULL COMMENT 't0: waktu tap/baca ESP32 (epoch ms)',
                  `timestamp_publish_or_request` BIGINT(20) NULL DEFAULT NULL COMMENT 't1: waktu publish MQTT ESP32 (epoch ms)',
                  `timestamp_broker_or_service_receive` BIGINT(20) NULL DEFAULT NULL COMMENT 't2: waktu diterima subscriber/service (epoch ms)',
                  `timestamp_database_commit` BIGINT(20) NULL DEFAULT NULL COMMENT 't3: waktu commit MySQL selesai (epoch ms)',
                  `timestamp_dashboard_visible` BIGINT(20) NULL DEFAULT NULL COMMENT 't4: waktu terlihat di dashboard (epoch ms)',
                  `transaction_status` VARCHAR(32) NOT NULL DEFAULT 'pending',
                  `database_record_count` INT(11) NOT NULL DEFAULT 0,
                  `duplicate_flag` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=terdeteksi duplikasi pesan/retransmission MQTT QoS 1',
                  `payload_bytes` INT(11) NOT NULL DEFAULT 0,
                  `network_bytes` INT(11) NOT NULL DEFAULT 0,
                  `notes_or_error_code` VARCHAR(255) NULL DEFAULT NULL,
                  `device_id` VARCHAR(64) NULL DEFAULT 'esp32-1',
                  `qos` TINYINT(1) NOT NULL DEFAULT 1,
                  `retransmit_count` INT(11) NOT NULL DEFAULT 0,
                  `server_process_ms` DECIMAL(10,2) NULL DEFAULT NULL,
                  `esp_rtt_ms` INT(11) NULL DEFAULT NULL,
                  `esp_free_heap` INT(11) NULL DEFAULT NULL,
                  `esp_rssi` INT(11) NULL DEFAULT NULL,
                  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `uniq_metric_tx_id` (`transaction_id`),
                  KEY `idx_test_id` (`test_id`),
                  KEY `idx_system_type` (`system_type`),
                  KEY `idx_created_at` (`created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        } catch (\Throwable $e) {}

        // Inisialisasi admin & event default HANYA jika database baru di-setup (admins kosong)
        $count = $pdo->query("SELECT COUNT(*) FROM `admins`")->fetchColumn();
        if ($count == 0) {
            $defaultHash = password_hash('admin123', PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT INTO `admins` (`username`, `password_hash`, `name`) VALUES (?, ?, ?)");
            $stmt->execute(['admin', $defaultHash, 'Administrator Presensi']);

            $eventCount = $pdo->query("SELECT COUNT(*) FROM `events`")->fetchColumn();
            if ($eventCount == 0) {
                $pdo->exec("INSERT INTO `events` (`name`, `description`, `event_date`, `is_active`) VALUES ('Kegiatan HIMA Umum', 'Presensi kegiatan reguler / program kerja HIMA', CURDATE(), 1)");
            }
        }
    } catch (Exception $e) {
        // Abaikan jika database user tidak memiliki privilege DDL tertentu
    }
}

// Session management with HTTPS and cookie security
function startSessionSafe() {
    if (session_status() === PHP_SESSION_NONE) {
        $secure = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') 
               || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
        session_set_cookie_params([
            'lifetime' => 86400 * 7,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        session_start();
    }
}

// CSRF token protection helpers
function generateCsrfToken() {
    startSessionSafe();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken($token) {
    startSessionSafe();
    return !empty($_SESSION['csrf_token']) && !empty($token) && hash_equals($_SESSION['csrf_token'], (string)$token);
}

function isLoggedIn() {
    startSessionSafe();
    return !empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
}

function getCurrentUser() {
    startSessionSafe();
    return $_SESSION['admin_user'] ?? [
        'id'       => 1,
        'username' => 'admin',
        'name'     => 'Administrator'
    ];
}

// Guard untuk halaman web (index.php)
function checkAuth() {
    if (!isLoggedIn()) {
        header('Location: login');
        exit;
    }
}

// Guard untuk API (Session Admin atau Device/Desktop API Key)
function checkApiAuth() {
    // 1. Cek autentikasi via API Key (Desktop Python Client / IoT Device)
    $expectedKey = defined('DEVICE_API_KEY') ? DEVICE_API_KEY : '';
    $providedKey = $_SERVER['HTTP_X_API_KEY'] ?? $_SERVER['HTTP_X_DEVICE_KEY'] ?? $_REQUEST['api_key'] ?? $_REQUEST['key'] ?? '';
    if (!empty($expectedKey) && !empty($providedKey) && hash_equals($expectedKey, (string)$providedKey)) {
        return true;
    }

    // Fallback akses lokal: Jika DEVICE_API_KEY belum dikonfigurasi dan request dari loopback
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
    if (empty($expectedKey) && in_array($remoteAddr, ['127.0.0.1', '::1'], true)) {
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        if (stripos($userAgent, 'python') !== false) {
            return true;
        }
    }

    // 2. Cek autentikasi via Session Admin (Web Browser)
    if (isLoggedIn()) {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
            $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '';
            // Validasi ketat token CSRF pada seluruh mutasi web
            if (empty($csrfToken) || !verifyCsrfToken($csrfToken)) {
                http_response_code(403);
                echo json_encode([
                    'status'  => 'error',
                    'success' => false,
                    'message' => 'Forbidden: Validasi token keamanan (CSRF) gagal.'
                ]);
                exit;
            }
        }
        return true;
    }

    http_response_code(401);
    echo json_encode([
        'status'  => 'error',
        'success' => false,
        'message' => 'Unauthorized: Sesi login atau API Key yang valid diperlukan.'
    ]);
    exit;
}

// Verifikasi akses perangkat IoT (ESP32 / ESP8266)
function verifyDeviceAccess() {
    $expectedKey = defined('DEVICE_API_KEY') ? DEVICE_API_KEY : '';
    if (!empty($expectedKey)) {
        $providedKey = $_SERVER['HTTP_X_DEVICE_KEY'] ?? $_SERVER['HTTP_X_API_KEY'] ?? $_GET['key'] ?? $_GET['api_key'] ?? '';
        return hash_equals($expectedKey, (string)$providedKey);
    }
    return true;
}

// Verifikasi akses MQTT Subscriber / Bridge Worker
function verifyMqttBridgeAccess() {
    $bridgeSecret = defined('MQTT_BRIDGE_SECRET') ? MQTT_BRIDGE_SECRET : '';
    $deviceKey    = defined('DEVICE_API_KEY') ? DEVICE_API_KEY : '';
    $provided     = $_SERVER['HTTP_X_BRIDGE_SECRET']
                 ?? $_SERVER['HTTP_X_WEBHOOK_SECRET']
                 ?? $_SERVER['HTTP_X_API_KEY']
                 ?? $_SERVER['HTTP_X_DEVICE_KEY']
                 ?? '';

    if (!empty($bridgeSecret)) {
        return !empty($provided) && hash_equals($bridgeSecret, (string)$provided);
    }
    if (!empty($deviceKey)) {
        return !empty($provided) && hash_equals($deviceKey, (string)$provided);
    }

    // Jika belum ada secret di .env, izinkan hanya dari loopback (pengembangan lokal) atau sesi admin login
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
    if (in_array($remoteAddr, ['127.0.0.1', '::1'], true)) {
        return true;
    }
    return isLoggedIn();
}

// Utility timestamp UTC dalam milidetik (epoch ms) untuk metrik t2/t3
function nowEpochMs() {
    return (int)round(microtime(true) * 1000);
}

// Helper Key-Value settings di tabel app_settings
function getAppSetting($db, $key, $default = null) {
    try {
        $stmt = $db->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ? LIMIT 1");
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        if ($row && $row['setting_value'] !== null) {
            return $row['setting_value'];
        }
    } catch (\Throwable $e) {}
    return $default;
}

function setAppSetting($db, $key, $value) {
    $stmt = $db->prepare("
        INSERT INTO app_settings (setting_key, setting_value)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    $stmt->execute([$key, (string)$value]);
}

function bumpConfigVersion($db) {
    try {
        $ver = (string)nowEpochMs();
        setAppSetting($db, 'mqtt_config_version', $ver);
        return $ver;
    } catch (\Throwable $e) {
        return (string)nowEpochMs();
    }
}

function getActiveSessionState($db) {
    $id     = getAppSetting($db, 'active_session_id', 'sesi_1');
    $name   = getAppSetting($db, 'active_session_name', 'Sesi 1 (Datang / Pagi)');
    $status = getAppSetting($db, 'active_session_status', 'aktif');
    if (!in_array($status, ['aktif', 'nonaktif'], true)) {
        $status = 'aktif';
    }
    return [
        'id'     => $id ?: 'sesi_1',
        'name'   => $name ?: 'Sesi 1 (Datang / Pagi)',
        'status' => $status,
    ];
}

function saveActiveSessionState($db, $id, $name, $status) {
    setAppSetting($db, 'active_session_id', $id);
    setAppSetting($db, 'active_session_name', $name);
    setAppSetting($db, 'active_session_status', $status);
    bumpConfigVersion($db);
    return [
        'id'     => $id,
        'name'   => $name,
        'status' => $status,
    ];
}

function getActiveTestId($db) {
    $default = defined('MQTT_DEFAULT_TEST_ID') ? MQTT_DEFAULT_TEST_ID : 'EXP-MQTT-01';
    $val = getAppSetting($db, 'active_test_id', $default);
    return !empty($val) ? $val : $default;
}

function setActiveTestId($db, $testId) {
    $clean = preg_replace('/[^A-Za-z0-9._-]/', '-', trim((string)$testId));
    if ($clean === '') {
        $clean = defined('MQTT_DEFAULT_TEST_ID') ? MQTT_DEFAULT_TEST_ID : 'EXP-MQTT-01';
    }
    $clean = substr($clean, 0, 64);
    setAppSetting($db, 'active_test_id', $clean);
    bumpConfigVersion($db);
    return $clean;
}

// CORS response headers for API requests
function setCorsHeaders() {
    header('Content-Type: application/json; charset=UTF-8');
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $serverHost = $_SERVER['SERVER_NAME'] ?? 'localhost';
    $allowedHosts = ['localhost', '127.0.0.1', $serverHost];
    $originHost = parse_url($origin, PHP_URL_HOST) ?: '';
    
    if ($origin && in_array($originHost, $allowedHosts, true)) {
        header("Access-Control-Allow-Origin: $origin");
        header('Access-Control-Allow-Credentials: true');
    }
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-CSRF-Token, X-Bridge-Secret, X-API-Key, X-Device-Key');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

// Send formatted JSON response
function sendJSON($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

