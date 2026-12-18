# Sistem B: MQTT via EMQX Public Broker (`mqtt-dev`)

Dokumentasi teknis arsitektur **Sistem B (MQTT via EMQX Public Broker)** untuk **Penelitian HIMATIF 2026**:
*Analisis Komparatif Performa Firebase Realtime Database dan MQTT pada Sistem Presensi Berbasis ESP32 dan NFC.*

> **Catatan Istilah:** Firebase Realtime Database adalah layanan database realtime berbasis cloud, sedangkan **MQTT** adalah protokol messaging dan **EMQX** adalah broker MQTT. Keduanya memiliki kategori berbeda dan dibandingkan secara end-to-end berdasarkan kesetaraan fungsi presensi.

---

## 1. Arsitektur End-to-End Sistem B

```text
Kartu NFC -> PN532 (SPI) -> ESP32 DevKit v1
    --[MQTT PUBLISH QoS 1: {prefix}/tap (t0, t1, transaction_id)]-->
EMQX Public Broker (broker.emqx.io)
    --[MQTT Subscribe QoS 1]-->
Python MQTT Subscriber Connector (python/mqtt_subscriber.py) [catat t2]
    --[HTTP POST + X-Bridge-Secret: api/mqtt_ingest.php]-->
Backend PHP + MySQL (UNIQUE transaction_id) [catat t3 setelah COMMIT]
    --[MQTT PUBLISH: {prefix}/response/{device_id} & {prefix}/live]-->
ESP32 (LCD + Buzzer) & Web Dashboard (WSS :8084) [catat t4 via requestAnimationFrame]
```

### Catatan Transparansi Hosting (Hostinger Shared Hosting)
- Shared hosting Hostinger umumnya **tidak menyediakan proses subscriber MQTT persisten** di latar belakang.
- Oleh karena itu, `python/mqtt_subscriber.py` dijalankan sebagai **subscriber/connector persisten** di mesin pengujian (laptop lab / VPS / server lokal) yang terhubung ke EMQX Public Broker dan meneruskan transaksi ke backend PHP/MySQL melalui `POST api/mqtt_ingest.php`.
- Untuk sinkronisasi perubahan sesi aktif dan acara aktif dari MySQL ke topik retained MQTT (`config/session` & `config/event`), selain publish langsung dari Dashboard Web saat terhubung WSS, `python/mqtt_subscriber.py` juga melakukan polling ke `GET api/mqtt_sync_state.php` setiap **`MQTT_CONFIG_POLL_INTERVAL=5` detik** (dapat diubah di `.env`). Mekanisme ini didokumentasikan secara transparan.

---

## 2. Spesifikasi Protokol & Parameter EMQX Public Broker

| Parameter | Nilai Default | Keterangan |
|---|---|---|
| **Broker Hostname** | `broker.emqx.io` | EMQX Public Broker (beban broker publik & latensi internet berada di luar kendali peneliti) |
| **Port ESP32 & Subscriber** | `1883` (TCP) / `8883` (TLS) | Dapat diatur via `MQTT_USE_TLS` di `.env` dan `#define MQTT_USE_TLS` di firmware ESP32 |
| **Port Web Dashboard** | `8084` (WSS) / `8083` (WS) | Browser HTTPS otomatis menggunakan `wss://broker.emqx.io:8084/mqtt` |
| **Topic Prefix** | `himatif/presensi/2026` | Namespace khusus untuk menghindari tabrakan topik di broker publik |
| **QoS** | `1` (At Least Once) | Dapat diubah ke `0` untuk pembandingan; QoS 1 wajib memakai idempotensi backend |
| **Retain** | `false` (transaksi), `true` (config & LWT) | Config sesi/acara dan status perangkat memakai retained message |
| **Clean Session** | `true` | Dapat dikonfigurasi di `.env` (`MQTT_CLEAN_SESSION`) dan firmware ESP32 |
| **Keep Alive** | `30` detik | Berlaku pada ESP32, Python subscriber, dan klien WSS dashboard |
| **Autentikasi** | Opsional (kosong di broker publik) | Jangan commit password/token/secret ke repositori publik |

### Struktur Topik MQTT

| Topik | Arah | QoS | Retain | Fungsi |
|---|---|---|---|---|
| `{prefix}/tap` | ESP32 → Subscriber | `1` | `false` | Mengirim transaksi tap NFC (`transaction_id`, `card_uid`, `t0`, `t1`) |
| `{prefix}/response/{device_id}` | Subscriber → ESP32 | `1` | `false` | Balasan hasil validasi MySQL untuk LCD & buzzer ESP32 |
| `{prefix}/live` | Subscriber → Dashboard | `1` | `false` | Broadcast live presensi agar dashboard memperbarui UI dan mencatat `t4` |
| `{prefix}/config/session` | Dashboard / Subscriber → ESP32 & Dashboard | `1` | `true` | Sinkronisasi sesi aktif (`id`, `name`, `status`) |
| `{prefix}/config/event` | Dashboard / Subscriber → ESP32 & Dashboard | `1` | `true` | Sinkronisasi acara/program kerja aktif |
| `{prefix}/device/{device_id}/status` | ESP32 → Subscriber & Dashboard | `1` | `true` | Status online heartbeat (30 detik) & Last Will and Testament (LWT) saat offline |
| `{prefix}/metrics/telemetry` | ESP32 → Subscriber | `0` | `false` | Telemetri RTT sisi ESP32, `free_heap`, `rssi`, dan byte respons |

### Contoh Payload JSON Tap (`{prefix}/tap`)
```json
{
  "transaction_id": "TX-esp32-1-1797610000123-0001",
  "card_uid": "DUMMY001",
  "device_id": "esp32-1",
  "session_id": "sesi_1",
  "timestamp_tap": 1797610000123,
  "timestamp_publish_or_request": 1797610000128,
  "qos": 1,
  "free_heap": 215040,
  "rssi": -54
}
```

---

## 3. Idempotensi & Pemisahan Duplikasi (QoS 1)

- Setiap tap kartu NFC di ESP32 menghasilkan `transaction_id` unik (`TX-{device_id}-{epoch_ms}-{seq}`).
- MySQL menerapkan constraint **`UNIQUE KEY uniq_attendance_tx_id (transaction_id)`** pada tabel `attendance` dan **`UNIQUE KEY uniq_metric_tx_id (transaction_id)`** pada tabel `mqtt_experiment_logs`.
- Jika terjadi retransmission QoS 1 dengan `transaction_id` yang sama:
  - Backend `api/mqtt_ingest.php` mendeteksi transaksi yang sudah tercatat, **tidak menyisipkan record ganda** ke `attendance`, dan menaikkan `retransmit_count` serta menetapkan `duplicate_flag = 1`.
  - Kolom `database_record_count` diverifikasi langsung lewat `SELECT COUNT(*) FROM attendance WHERE transaction_id = ?`, sehingga **duplikasi pesan MQTT** (`duplicate_flag = 1`) terpisah secara tegas dari **duplikasi presensi di database** (`database_record_count > 1`).

---

## 4. Empat Metrik Evaluasi & Skema Dataset 15 Kolom

1. **End-to-End Latency (`T_E2E = t4 - t0`):**
   - `t0` (`timestamp_tap`): kartu NFC terbaca oleh PN532 pada ESP32 (sinkron NTP).
   - `t1` (`timestamp_publish_or_request`): tepat sebelum `mqtt.publish()` pada ESP32.
   - `t2` (`timestamp_broker_or_service_receive`): pesan tap diterima di `python/mqtt_subscriber.py`.
   - `t3` (`timestamp_database_commit`): transaksi `COMMIT` di MySQL selesai (`api/mqtt_ingest.php`).
   - `t4` (`timestamp_dashboard_visible`): transaksi selesai dirender pada dashboard browser (`requestAnimationFrame` di `assets/mqtt-service.js`).
   - **`PUBACK` dari EMQX tidak pernah digunakan sebagai waktu akhir transaksi.**
2. **Transmission Success Rate (`%`):** proporsi transaksi valid yang diterima, divalidasi, dan tersimpan di database sesuai aturan.
3. **Data Consistency (`%`):** proporsi transaksi dengan `database_record_count` sesuai ekspektasi (`1` untuk `registered`/`already_attended`, `0` untuk `unknown`/`not_allowed`).
4. **Network Overhead:**
   - `payload_bytes`: ukuran UTF-8 payload JSON tap.
   - `network_bytes`: ukuran paket lapisan aplikasi MQTT (fixed header + variable header + topik + Packet ID + payload + PUBACK + respons). Header IP/TCP, DNS, TLS handshake, dan keepalive MQTT tidak termasuk dalam perhitungan otomatis ini dan perlu dicatat terpisah bila diukur dengan Wireshark.

Ekspor CSV melalui tombol **Export CSV (15 Kolom)** di Dashboard (`GET api/mqtt_metrics.php?format=csv`) menghasilkan tepat 15 kolom standar `AGENTS.md`:
`test_id`, `system_type`, `transaction_id`, `card_uid`, `timestamp_tap`, `timestamp_publish_or_request`, `timestamp_broker_or_service_receive`, `timestamp_database_commit`, `timestamp_dashboard_visible`, `transaction_status`, `database_record_count`, `duplicate_flag`, `payload_bytes`, `network_bytes`, `notes_or_error_code`.

---

## 5. Cara Menjalankan & Menguji

### A. Backend PHP & MySQL
1. Salin `.env.example` menjadi `.env` dan isi kredensial MySQL serta `MQTT_BRIDGE_SECRET` (string acak kuat).
2. Jika auto-migrasi di `config.php` tidak memiliki privilege DDL di hosting, jalankan `sql/mqtt_emqx_migration.sql` di phpMyAdmin.
3. Buka Dashboard Web dan login sebagai admin; status koneksi `TERHUBUNG (WSS)` akan muncul di bilah Live Feed.

### B. Python MQTT Subscriber Connector
```bash
pip install -r python/requirements_mqtt.txt
python python/mqtt_subscriber.py
```

Untuk uji cepat end-to-end (termasuk uji idempotensi retransmission QoS 1 dengan UID dummy):
```bash
python python/mqtt_subscriber.py --simulate-tap DUMMY001 --simulate-duplicate
```

### C. Firmware ESP32 + PN532
1. Buka `arduino/presensi_esp32_mqtt_emqx/presensi_esp32_mqtt_emqx.ino` di Arduino IDE.
2. Pilih board **ESP32 Dev Module** dan pastikan 5 library terpasang (`WiFiManager`, `Adafruit PN532`, `LiquidCrystal I2C`, `MQTT` oleh Joel Gaehwiler, `ArduinoJson` v7.x).
3. Pastikan `MQTT_TOPIC_PREFIX` sama dengan nilai di `.env`.
4. Upload ke ESP32 dan buka Serial Monitor (`115200` baud) untuk memverifikasi sinkronisasi NTP, koneksi EMQX, serta log `[BENCH]`.
