# Panduan Setup & Benchmark EMQX Cloud MQTT (Branch `mqtt-emqx`)

Dokumentasi ini membahas migrasi jalur komunikasi IoT Sistem Presensi RFID HIMATIF dari Firebase Realtime Database (branch `main`) ke EMQX Cloud Serverless dengan backend PHP/MySQL di Hostinger (branch `mqtt-emqx`). Seluruh wiring hardware, pinout NodeMCU ESP8266, tampilan LCD 16x2, pola buzzer, dan WiFiManager tetap identik agar perbandingan penelitian hanya menguji perbedaan protokol dan arsitektur komunikasi.

---

## 1. Perbandingan Arsitektur: `main` vs `mqtt-emqx`

| Aspek | Branch `main` (Firebase RTDB) | Branch `mqtt-emqx` (EMQX Cloud + MySQL) |
|---|---|---|
| Jalur tap ESP8266 | Beberapa request HTTPS REST per tap (`/users`, `/active_session`, `/event_committees`, `/attendance_today`, `/log_presensi`) | 1 pesan publish MQTT TLS (port `8883`) ke `himatif/presensi/tap`; validasi penuh di server PHP/MySQL |
| Sinkronisasi sesi/acara | Polling HTTP berkala setiap 4 detik saat standby | Push instan via MQTT Retained Message (`himatif/presensi/config/session` dan `himatif/presensi/config/event`) |
| Pembaruan dashboard web | Listener Firebase JS SDK + sinkronisasi PHP | Langganan MQTT-over-WSS (`wss://...:8084/mqtt`) pada `himatif/presensi/live`, `device/+/status`, dan `config/#` |
| Deteksi alat offline | Heartbeat REST setiap 20 detik, dianggap offline setelah 60 detik tidak mengirim data | Last Will and Testament (LWT) otomatis dari broker saat koneksi TCP/TLS terputus + heartbeat retained 30 detik |
| Sumber kebenaran data | Tersebar antara Firebase RTDB dan MySQL Hostinger | Tunggal di MySQL Hostinger (`app_settings`, `events`, `attendance`, `mqtt_metrics`) |

Alur satu kali tap pada branch `mqtt-emqx`:
1. ESP8266 membaca UID kartu PN532 dan menerbitkan JSON ke topik `himatif/presensi/tap`.
2. Rule Engine EMQX meneruskan pesan via HTTP POST Webhook ke `api/mqtt_webhook.php` dengan header `X-Webhook-Secret`.
3. Server PHP memvalidasi UID, kepanitiaan/target audiens, status duplikat, dan keterlambatan di MySQL, lalu memanggil EMQX REST API v5 untuk mempublikasikan hasil ke `himatif/presensi/response/esp8266-1` dan `himatif/presensi/live`.
4. ESP8266 menerima respons, mencatat `rtt_ms`, menampilkan nama/status di LCD, membunyikan buzzer, serta mengirim telemetri RTT ke `himatif/presensi/metrics/rtt` (QoS `0`).

---

## 2. Konfigurasi EMQX Cloud Serverless

Gunakan deployment EMQX Cloud Serverless dengan alamat broker `y03dca09.ala.asia-southeast1.emqxsl.com` (TLS MQTT port `8883`, WSS port `8084`, REST API v5 port `8443`). Buka EMQX Cloud Console dan siapkan empat komponen berikut.

### A. Access Control -> Authentication
Buat dua akun autentikasi terpisah menggunakan Built-in Database (Username/Password):
1. `esp8266_device`: kredensial khusus perangkat pembaca RFID ESP8266.
2. `web_client`: kredensial read-only khusus browser Dashboard Web (WSS).

Simpan password masing-masing secara aman; jangan pernah memakai akun yang sama untuk perangkat keras dan browser.

### B. Access Control -> Authorization (ACL)
Terapkan prinsip hak akses minimum agar kredensial browser yang dimuat via `api/mqtt_config.php` tidak dapat memalsukan data tap atau mengubah konfigurasi sesi.

Untuk username `web_client`:
- Allow `SUBSCRIBE` pada `himatif/presensi/#`
- Deny `PUBLISH` pada `#`

Untuk username `esp8266_device`:
- Allow `PUBLISH` pada:
  - `himatif/presensi/tap`
  - `himatif/presensi/metrics/rtt`
  - `himatif/presensi/device/esp8266-1/status`
- Allow `SUBSCRIBE` pada:
  - `himatif/presensi/response/esp8266-1`
  - `himatif/presensi/config/#`
- Deny akses lain di luar daftar topik di atas.

Jika nanti memakai lebih dari satu reader (misalnya `esp8266-2`), sesuaikan pola topik device menjadi `himatif/presensi/device/esp8266-2/status` dan `himatif/presensi/response/esp8266-2`.

### C. Access Control -> API Keys
Buka menu **Access Control -> API Keys**, buat kunci baru, lalu catat:
- App ID -> diisi ke `EMQX_API_KEY` di `.env`
- App Secret -> diisi ke `EMQX_API_SECRET` di `.env`

Backend `api/mqtt_helper.php` memakai Basic Auth dengan pasangan kunci ini untuk mempublikasikan pesan lewat `https://y03dca09.ala.asia-southeast1.emqxsl.com:8443/api/v5/publish`.

### D. Data Integration -> Webhook
Buat Connector HTTP Server dan Rule baru agar setiap tap dan laporan RTT langsung masuk ke PHP Hostinger:
- **URL**: `https://<domain-hostinger>/api/mqtt_webhook.php`
- **Method**: `POST`
- **Headers**:
  - `Content-Type: application/json`
  - `X-Webhook-Secret: <secret-acak-panjang>` (harus sama persis dengan `EMQX_WEBHOOK_SECRET` di `.env`)
- **Rule SQL**:
  ```sql
  SELECT topic, payload FROM "himatif/presensi/tap", "himatif/presensi/metrics/rtt"
  ```
- **Body Template**:
  ```json
  {"topic":"${topic}","payload":${payload}}
  ```
  Endpoint `api/mqtt_webhook.php` juga mendukung format payload ter-stringifikasi (`"payload":"${payload}"`), jadi keduanya aman diproses tanpa error parsing.

---

## 3. Deploy Backend PHP/MySQL di Hostinger

1. Unggah kode branch `mqtt-emqx` ke direktori publik Hostinger (`public_html`).
2. Salin file `.env.example` menjadi `.env`, lalu lengkapi kredensial MySQL dan EMQX:
   ```dotenv
   DB_HOST=localhost
   DB_PORT=3306
   DB_NAME=u123456789_db
   DB_USER=u123456789_db
   DB_PASS=<password-mysql-hostinger>

   EMQX_HOST=y03dca09.ala.asia-southeast1.emqxsl.com
   EMQX_MQTT_PORT=8883
   EMQX_WS_PORT=8084
   EMQX_API_URL=https://y03dca09.ala.asia-southeast1.emqxsl.com:8443/api/v5
   EMQX_API_KEY=<app-id-emqx>
   EMQX_API_SECRET=<app-secret-emqx>
   EMQX_WEB_USER=web_client
   EMQX_WEB_PASS=<password-web-client>
   EMQX_WEBHOOK_SECRET=<secret-acak-sama-dengan-header-webhook>
   MQTT_TOPIC_PREFIX=himatif/presensi
   ```
   Pastikan file `.env` tidak bisa diakses publik lewat browser (periksa aturan `.htaccess`).
3. Buka halaman web dashboard sekali di browser. Fungsi `getDB()` di `config.php` menjalankan auto-migrasi secara otomatis untuk membuat tabel `app_settings` (menyimpan sesi aktif) dan `mqtt_metrics` (menyimpan log benchmark), sehingga Anda tidak perlu mengimpor SQL secara manual lewat phpMyAdmin.
4. Masuk menggunakan akun admin dashboard. Setelah login, badge koneksi pada kartu **Benchmark Protokol EMQX MQTT** akan berubah dari `MENGHUBUNGKAN...` menjadi `TERHUBUNG (WSS)`.

---

## 4. Upload Firmware ESP8266 (`presensi_emqx_mqtt.ino`)

Buka file `arduino/presensi_emqx_mqtt/presensi_emqx_mqtt.ino` menggunakan Arduino IDE (Board: `NodeMCU 1.0 (ESP-12E Module)`).

### Library yang Harus Terpasang
Install 5 library berikut melalui **Sketch -> Include Library -> Manage Libraries**:
1. `WiFiManager` oleh tzapu / tablatronix
2. `Adafruit PN532` oleh Adafruit
3. `LiquidCrystal I2C` oleh Frank de Brabander
4. `MQTT` oleh Joel Gaehwiler (`256dpi/arduino-mqtt`, menyediakan `#include <MQTT.h>`)
5. `ArduinoJson` versi 7.x oleh Benoit Blanchon

### Pengaturan Kredensial, QoS, dan Sertifikat TLS (`emqxsl-ca.crt`)
1. Ubah placeholder `MQTT_USER` dan `MQTT_PASS` pada bagian atas sketch sesuai user `esp8266_device` yang dibuat di EMQX Cloud Console:
   ```cpp
   #define MQTT_USER "esp8266_device"
   #define MQTT_PASS "<password-esp8266-device>"
   ```
2. Untuk menguji perbandingan **QoS 0 vs QoS 1**, ubah konstanta berikut lalu upload ulang:
   ```cpp
   #define MQTT_QOS 1 // Ubah ke 0 untuk skenario uji QoS 0
   ```
3. Secara bawaan, `USE_CA_CERT` bernilai `false` (`net.setInsecure()`) agar pengujian awal berjalan cepat di atas koneksi TLS port `8883`. Untuk mengaktifkan validasi rantai sertifikat (TLS pinning ketat):
   - Unduh file `emqxsl-ca.crt` dari EMQX Cloud Console (**Overview -> Download CA**).
   - Buka file tersebut dengan editor teks, salin seluruh isi dari `-----BEGIN CERTIFICATE-----` hingga `-----END CERTIFICATE-----`, lalu tempel ke konstanta `EMQX_ROOT_CA` di sketch.
   - Ubah `#define USE_CA_CERT false` menjadi `#define USE_CA_CERT true`. Saat mode ini aktif, firmware otomatis menunggu sinkronisasi jam NTP sebelum `mqtt.connect()` agar BearSSL bisa memvalidasi masa berlaku sertifikat.

### Setup Wi-Fi di Lapangan
Perilaku WiFiManager tetap sama seperti versi Firebase: jika jaringan Wi-Fi tersimpan tidak ditemukan, ESP8266 membuka hotspot `HIMATIF-Presensi` (password `himatif123`). Untuk menghapus Wi-Fi lama secara paksa, tekan dan tahan tombol `FLASH` (`GPIO0`) selama 3 detik saat board baru dinyalakan.

---

## 5. Panduan Pengambilan Data Benchmark Penelitian

Sebelum memulai sesi pengujian baru (misalnya berpindah dari skenario QoS 1 ke QoS 0, atau membandingkan kondisi jaringan berbeda), klik tombol **Reset Log Uji** di kartu **Benchmark Protokol EMQX MQTT** agar sampel lama tidak tercampur.

### A. Membaca Kartu Benchmark dan Export CSV di Dashboard
Kartu **Benchmark Protokol EMQX MQTT** di halaman utama menyajikan 5 metrik ringkasan secara real-time:
- **Total Sampel**: jumlah transaksi tap yang tercatat di tabel `mqtt_metrics`.
- **Rata-rata RTT ESP**: rata-rata waktu bolak-balik (ms) dari saat ESP8266 menerbitkan `himatif/presensi/tap` hingga menerima balasan di `himatif/presensi/response/esp8266-1`.
- **Proses Server**: rata-rata waktu eksekusi kueri MySQL dan validasi bisnis di `api/mqtt_webhook.php` (ms).
- **Ukuran Payload**: rata-rata ukuran payload JSON tap (byte).
- **Free Heap ESP**: rata-rata sisa RAM bebas ESP8266 (byte) saat transaksi berlangsung.

Klik tombol **Export CSV Metrik** (mengakses `api/mqtt_metrics.php?format=csv`) untuk mengunduh seluruh baris data mentah (`mqtt_benchmark_YYYYMMDD_HHMMSS.csv`) berisi kolom: `ID`, `Req ID`, `Device ID`, `UID`, `Status`, `QoS`, `Payload (Bytes)`, `Server Process (ms)`, `EMQX Publish (ms)`, `ESP RTT (ms)`, `ESP Free Heap (Bytes)`, `ESP RSSI (dBm)`, dan `Created At`.

### B. Mengambil Log Serial `[BENCH]` dari ESP8266
Hubungkan ESP8266 ke laptop dan buka Serial Monitor pada baud rate `115200`. Setiap kali tap selesai diproses, firmware mencetak satu baris terstruktur berformat CSV:
```text
[BENCH_HEADER] req_id,uid,status,qos,rtt_ms,server_ms,free_heap,rssi
[BENCH] 12,A1B2C3D4,registered,1,318,24.50,28100,-58
```
Salin baris yang diawali `[BENCH]` untuk cross-check dengan hasil CSV server, terutama jika ingin memeriksa selisih antara total RTT di sisi perangkat keras dengan waktu proses server (`rtt_ms - server_ms` mencerminkan gabungan latensi jaringan + broker + webhook).

### C. Parameter Utama Perbandingan Firebase RTDB vs EMQX MQTT
Untuk menjaga eksperimen tetap objektif, gunakan kartu RFID, lokasi Wi-Fi, dan jumlah sampel tap yang sama (misalnya 30-50 tap per skenario) lalu bandingkan 4 indikator inti:
1. **Latensi End-to-End (RTT)**: bandingkan durasi mulai kartu terbaca hingga LCD menampilkan nama/status (pada MQTT tercatat langsung di `esp_rtt_ms`, bandingkan pula QoS 0 vs QoS 1).
2. **Ukuran Payload & Jumlah Transaksi Jaringan**: pada EMQX MQTT setiap tap hanya mengirim 1 pesan ringkas (~90-120 byte) dan menerima 1 respons, tanpa polling status sesi tiap 4 detik seperti pada Firebase RTDB.
3. **Konsumsi Memori (Free Heap RAM)**: bandingkan sisa `ESP.getFreeHeap()` saat standby dan saat puncak tap untuk melihat perbedaan beban library `MQTT` + `ArduinoJson` dibanding `Firebase_ESP_Client`.
4. **Kecepatan Deteksi Offline**: cabut daya ESP8266 secara mendadak sambil menyalakan stopwatch, lalu catat waktu hingga indikator dashboard berubah menjadi `OFFLINE (LWT)` pada branch `mqtt-emqx` (tergantung `keepAlive` 30 detik broker) dibanding batas timeout heartbeat 60 detik pada branch `main`.
