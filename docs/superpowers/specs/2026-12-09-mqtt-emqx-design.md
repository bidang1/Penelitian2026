# Desain Arsitektur — Branch `mqtt-emqx` (Sistem Presensi HIMATIF via EMQX Cloud Serverless)

## 1. Tujuan & Konteks Penelitian
Membangun versi **MQTT (EMQX Cloud Serverless)** pada branch git baru (`mqtt-emqx`, bercabang dari `main`) dengan antarmuka web, skema bisnis, dan perangkat keras ESP8266+PN532 yang identik dengan versi Firebase di `main`. Tujuannya agar perbandingan performa (**latensi end-to-end, ukuran payload, penggunaan RAM ESP8266, deteksi offline LWT vs heartbeat, dan reliabilitas QoS**) berlangsung secara adil (*apple-to-apple*) di region cloud yang sama (`asia-southeast1`).

## 2. Pendekatan Terpilih
**Opsi A — Server-Driven (EMQX Webhook + REST API v5 + MySQL + Browser WSS)**:
- ESP8266 publish tap 1x ke `himatif/presensi/tap` (QoS 0/1) via MQTTS `:8883`.
- EMQX Cloud Serverless Data Integration (Webhook) mengirim `HTTP POST` ke `api/mqtt_webhook.php` di Hostinger (terlindungi header `X-Webhook-Secret`).
- PHP memvalidasi ke MySQL (Single Source of Truth) lalu publish balasan via EMQX REST API v5 (`https://y03dca09.ala.asia-southeast1.emqxsl.com:8443/api/v5/publish`) ke `himatif/presensi/response/{device_id}` dan `himatif/presensi/live`.
- Web Dashboard terhubung ke EMQX via WSS `:8084` (`mqtt.js`) menggunakan kredensial terbatas dari endpoint terautentikasi `api/mqtt_config.php`.
- Perubahan sesi/acara dari admin disimpan ke MySQL dan di-publish sebagai Retained Message ke `himatif/presensi/config/session` dan `himatif/presensi/config/event`.
- Status perangkat ESP8266 memakai LWT pada `himatif/presensi/device/{device_id}/status` (Retained, QoS 1).
- Metrik perbandingan dicatat otomatis ke tabel `mqtt_metrics` dan dapat diekspor ke CSV melalui `api/mqtt_metrics.php`.
