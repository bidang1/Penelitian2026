-- ============================================================
-- Migration SQL: Sistem B (MQTT via EMQX Public Broker)
-- Penelitian HIMATIF 2026
-- ============================================================
-- Jalankan file ini di phpMyAdmin / MySQL jika auto-migrasi
-- di config.php tidak memiliki privilege DDL.
-- ============================================================

-- 1. Tambahkan kolom transaction_id (UNIQUE) pada tabel attendance
--    untuk menjamin idempotensi transaksi pada MQTT QoS 1
--    (Kompatibel dengan MySQL 5.7/8.0 dan MariaDB 10.x/11.x secara idempoten)
SET @has_tx_col = (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'attendance'
    AND COLUMN_NAME = 'transaction_id'
);
SET @sql_add_tx_col = IF(
  @has_tx_col = 0,
  'ALTER TABLE `attendance` ADD COLUMN `transaction_id` VARCHAR(64) NULL DEFAULT NULL AFTER `id`',
  'SELECT 1'
);
PREPARE stmt_add_tx_col FROM @sql_add_tx_col;
EXECUTE stmt_add_tx_col;
DEALLOCATE PREPARE stmt_add_tx_col;

SET @has_tx_idx = (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'attendance'
    AND INDEX_NAME = 'uniq_attendance_tx_id'
);
SET @sql_add_tx_idx = IF(
  @has_tx_idx = 0,
  'ALTER TABLE `attendance` ADD UNIQUE KEY `uniq_attendance_tx_id` (`transaction_id`)',
  'SELECT 1'
);
PREPARE stmt_add_tx_idx FROM @sql_add_tx_idx;
EXECUTE stmt_add_tx_idx;
DEALLOCATE PREPARE stmt_add_tx_idx;

-- 2. Tabel app_settings (Single Source of Truth untuk sesi aktif, test_id, versi config)
CREATE TABLE IF NOT EXISTS `app_settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` TEXT DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. Tabel mqtt_experiment_logs
--    Memuat 15 kolom standar AGENTS.md §6 + kolom telemetri perangkat ESP32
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
