/*
 * ============================================================
 * SISTEM PRESENSI MAHASISWA - SISTEM B (MQTT via EMQX PUBLIC BROKER)
 * Penelitian HIMATIF 2026
 * ------------------------------------------------------------
 * Hardware : ESP32 DevKit v1 (Dual-Core Wi-Fi)
 * NFC      : PN532 (Mode SPI - VSPI Default ESP32)
 * Display  : LCD 16x2 I2C (Alamat 0x27)
 * Buzzer   : Active Buzzer 3.3V/5V (GPIO25)
 * Broker   : EMQX Public Broker (broker.emqx.io)
 * Protokol : MQTT v3.1.1 (TCP 1883 atau TLS 8883, QoS 1, LWT, Retained Config)
 * Fitur    : WiFiManager Captive Portal + NTP Epoch ms (t0, t1) + transaction_id Unik
 * ============================================================
 *
 * LIBRARY WAJIB (Arduino IDE -> Library Manager):
 *   1. WiFiManager      oleh tzapu
 *   2. Adafruit PN532   oleh Adafruit
 *   3. LiquidCrystal I2C oleh Frank de Brabander
 *   4. MQTT             oleh Joel Gaehwiler (256dpi/arduino-mqtt)
 *   5. ArduinoJson      versi 7.x oleh Benoit Blanchon
 *
 * WIRING HARDWARE ESP32 DEVKIT V1:
 *   PN532 (Mode SPI - pastikan DIP switch PN532 di posisi SPI):
 *     PN532 VCC  -> 3.3V (pin 3V3 ESP32)
 *     PN532 GND  -> GND
 *     PN532 SCK  -> GPIO18 (VSPI SCK)
 *     PN532 MISO -> GPIO19 (VSPI MISO)
 *     PN532 MOSI -> GPIO23 (VSPI MOSI)
 *     PN532 SS   -> GPIO5  (VSPI CS / SS)
 *
 *   LCD 16x2 I2C:
 *     LCD VCC    -> VIN (5V)
 *     LCD GND    -> GND
 *     LCD SDA    -> GPIO21 (I2C SDA)
 *     LCD SCL    -> GPIO22 (I2C SCL)
 *
 *   Buzzer:
 *     Buzzer +   -> GPIO25
 *     Buzzer -   -> GND
 *
 *   Reset Wi-Fi Manual:
 *     Tahan tombol BOOT bawaan ESP32 (GPIO0) selama 3 detik saat menyala.
 * ============================================================
 */

#include <Arduino.h>
#include <WiFi.h>
#include <WiFiClient.h>
#include <WiFiClientSecure.h>
#include <WebServer.h>
#include <WiFiManager.h>
#include <SPI.h>
#include <Wire.h>
#include <Adafruit_PN532.h>
#include <LiquidCrystal_I2C.h>
#include <MQTT.h>
#include <ArduinoJson.h>
#include <time.h>
#include <sys/time.h>

// ============================================================
// KONFIGURASI EMQX PUBLIC BROKER (DOKUMENTASIKAN DI ARTIKEL)
// ============================================================
#define MQTT_BROKER_HOST   "broker.emqx.io"
#define MQTT_USE_TLS       false        // false = TCP 1883, true = TLS/MQTTS 8883
#define MQTT_PORT          1883
#define MQTT_TLS_PORT      8883

// Opsional autentikasi (kosongkan untuk EMQX Public Broker standar)
#define MQTT_USERNAME      ""
#define MQTT_PASSWORD      ""

// Namespace topik unik untuk menghindari tabrakan di EMQX Public Broker
#define MQTT_TOPIC_PREFIX  "himatif/presensi/2026"
#define DEVICE_ID          "esp32-1"

// Parameter protokol MQTT
#define MQTT_QOS           1            // 1 = At Least Once (wajib idempotensi backend), 0 = At Most Once
#define MQTT_KEEPALIVE     30           // detik
#define MQTT_CLEAN_SESSION true

// Jika MQTT_USE_TLS == true, isi CA cert atau aktifkan TLS insecure untuk uji awal
#define MQTT_TLS_INSECURE  true

// Captive Portal WiFiManager (setup Wi-Fi lapangan via HP)
#define AP_SSID            "HIMATIF-Presensi-ESP32"
#define AP_PASS            "himatif2026"

// Konfigurasi NTP (WIB = UTC+7)
#define NTP_SERVER_1       "pool.ntp.org"
#define NTP_SERVER_2       "time.nist.gov"
#define NTP_SERVER_3       "id.pool.ntp.org"
#define GMT_OFFSET_SEC     (7 * 3600)
#define DAYLIGHT_OFFSET    0

// ============================================================
// KONFIGURASI PIN ESP32
// ============================================================
#define PN532_SS           5    // VSPI CS (GPIO5)
#define BUZZER_PIN         25   // GPIO25 (aman saat boot)
#define RESET_WIFI_PIN     0    // Tombol BOOT bawaan ESP32 (GPIO0)

#define LCD_ADDR           0x27
#define LCD_COLS           16
#define LCD_ROWS           2

// ============================================================
// OBJEK PERANGKAT & KLIEN JARINGAN
// ============================================================
Adafruit_PN532    nfc(PN532_SS);
LiquidCrystal_I2C lcd(LCD_ADDR, LCD_COLS, LCD_ROWS);

#if MQTT_USE_TLS
WiFiClientSecure netClient;
#else
WiFiClient netClient;
#endif

// Buffer MQTT 1024 byte agar cukup untuk payload JSON + metadata
MQTTClient mqtt(1024);

// ============================================================
// TOPIK MQTT (DIINISIALISASI DI setup())
// ============================================================
String topicTap;
String topicResponse;
String topicTelemetry;
String topicStatus;
String topicConfigWildcard;
String topicConfigSession;
String topicConfigEvent;

// ============================================================
// STATE APLIKASI & INSTRUMENTASI PENELITIAN
// ============================================================
String activeSessionId     = "sesi_1";
String activeSessionName   = "Sesi 1";
String activeSessionStatus = "aktif";
String activeEventName     = "Presensi HIMA";

uint32_t txSequence        = 0;
String   pendingTxId       = "";
String   pendingUid        = "";
unsigned long pendingTapMs = 0;
bool     waitingResponse   = false;
const unsigned long RESPONSE_TIMEOUT_MS = 10000;

unsigned long lastTapMillis   = 0;
String        lastTapUid      = "";
const unsigned long DEBOUNCE_MS = 1500;

unsigned long lastHeartbeatMs = 0;
const unsigned long HEARTBEAT_INTERVAL_MS = 30000;

unsigned long lastReconnectAttemptMs = 0;
const unsigned long RECONNECT_INTERVAL_MS = 3000;

// State machine LCD non-blocking
unsigned long lcdResetAtMs = 0;
bool          lcdIsStandby = true;

// ============================================================
// HELPER WAKTU, BUZZER, & LCD
// ============================================================
int64_t getEpochMs() {
  struct timeval tv;
  gettimeofday(&tv, nullptr);
  // Pastikan NTP sudah tersinkronisasi (epoch > 2024-01-01)
  if (tv.tv_sec < 1704067200LL) {
    return 0;
  }
  return ((int64_t)tv.tv_sec * 1000LL) + (int64_t)(tv.tv_usec / 1000LL);
}

void beep(int count, int onMs = 70, int offMs = 60) {
  for (int i = 0; i < count; i++) {
    digitalWrite(BUZZER_PIN, HIGH);
    delay(onMs);
    digitalWrite(BUZZER_PIN, LOW);
    if (i < count - 1) delay(offMs);
  }
}

String fitLcd(const String& text) {
  String s = text;
  if (s.length() > LCD_COLS) {
    s = s.substring(0, LCD_COLS);
  }
  while (s.length() < LCD_COLS) {
    s += ' ';
  }
  return s;
}

void showLcd(const String& line1, const String& line2, unsigned long holdMs = 0) {
  lcd.setCursor(0, 0);
  lcd.print(fitLcd(line1));
  lcd.setCursor(0, 1);
  lcd.print(fitLcd(line2));
  if (holdMs > 0) {
    lcdIsStandby = false;
    lcdResetAtMs = millis() + holdMs;
  } else {
    lcdIsStandby = true;
    lcdResetAtMs = 0;
  }
}

void showStandbyScreen() {
  String line1 = activeEventName.length() > 0 ? activeEventName : "SIAP PRESENSI";
  String sessTag = activeSessionId;
  if (activeSessionStatus == "nonaktif") {
    sessTag += " [TELAT]";
  } else {
    sessTag += " [MQTT]";
  }
  showLcd(line1, sessTag, 0);
}

String uidToHex(const uint8_t* uid, uint8_t uidLength) {
  String hexStr = "";
  for (uint8_t i = 0; i < uidLength; i++) {
    if (uid[i] < 0x10) hexStr += '0';
    hexStr += String(uid[i], HEX);
  }
  hexStr.toUpperCase();
  return hexStr;
}

String generateTransactionId(int64_t epochMs) {
  txSequence++;
  char seqBuf[12];
  snprintf(seqBuf, sizeof(seqBuf), "%04lu", (unsigned long)txSequence);
  if (epochMs > 0) {
    char tsBuf[24];
    snprintf(tsBuf, sizeof(tsBuf), "%lld", (long long)epochMs);
    return String("TX-") + DEVICE_ID + "-" + tsBuf + "-" + seqBuf;
  }
  return String("TX-") + DEVICE_ID + "-M" + String(millis()) + "-" + seqBuf;
}

// Estimasi ukuran wire paket MQTT untuk pencatatan telemetri respons
int estimateMqttWireBytes(const String& topic, int payloadLen, int qos) {
  int varHeader = 2 + topic.length() + (qos > 0 ? 2 : 0);
  int remLen = varHeader + payloadLen;
  int remFieldBytes = (remLen < 128) ? 1 : (remLen < 16384 ? 2 : 3);
  int puback = (qos == 1) ? 4 : 0;
  return 1 + remFieldBytes + remLen + puback;
}

// ============================================================
// PUBLISH STATUS ONLINE & TELEMETRI
// ============================================================
void publishDeviceOnline() {
  if (!mqtt.connected()) return;
  JsonDocument doc;
  doc["device_id"] = DEVICE_ID;
  doc["status"]    = "online";
  doc["lwt"]       = false;
  doc["ip"]        = WiFi.localIP().toString();
  doc["heap"]      = (uint32_t)ESP.getFreeHeap();
  doc["rssi"]      = WiFi.RSSI();
  doc["ts_ms"]     = getEpochMs();

  String out;
  serializeJson(doc, out);
  mqtt.publish(topicStatus, out, true, MQTT_QOS); // retained = true
}

void publishTelemetry(const String& txId, long rttMs, int responseWireBytes) {
  if (!mqtt.connected()) return;
  JsonDocument doc;
  doc["transaction_id"]         = txId;
  doc["device_id"]              = DEVICE_ID;
  if (rttMs >= 0) {
    doc["esp_rtt_ms"]           = rttMs;
  }
  doc["esp_free_heap"]          = (uint32_t)ESP.getFreeHeap();
  doc["esp_rssi"]               = WiFi.RSSI();
  doc["response_network_bytes"] = responseWireBytes;

  String out;
  serializeJson(doc, out);
  // QoS 0 untuk telemetri agar tidak menambah beban ACK ekstra
  mqtt.publish(topicTelemetry, out, false, 0);
}

// ============================================================
// HANDLER PESAN MQTT MASUK
// ============================================================
void onMqttMessage(String& topic, String& payload) {
  JsonDocument doc;
  DeserializationError err = deserializeJson(doc, payload);
  if (err) {
    Serial.printf("[MQTT] JSON parse error di %s: %s\n", topic.c_str(), err.c_str());
    return;
  }

  // 1. Sinkronisasi Sesi Aktif (Retained Message)
  if (topic == topicConfigSession) {
    if (!doc["id"].isNull())     activeSessionId     = doc["id"].as<String>();
    if (!doc["name"].isNull())   activeSessionName   = doc["name"].as<String>();
    if (!doc["status"].isNull()) activeSessionStatus = doc["status"].as<String>();
    Serial.printf("[CONFIG] Sesi aktif: %s (%s) [%s]\n",
                  activeSessionId.c_str(), activeSessionName.c_str(), activeSessionStatus.c_str());
    if (lcdIsStandby) showStandbyScreen();
    return;
  }

  // 2. Sinkronisasi Acara Aktif (Retained Message)
  if (topic == topicConfigEvent) {
    if (!doc["name"].isNull() && doc["name"].as<String>().length() > 0) {
      activeEventName = doc["name"].as<String>();
    } else {
      activeEventName = "Presensi HIMA";
    }
    Serial.printf("[CONFIG] Acara aktif: %s\n", activeEventName.c_str());
    if (lcdIsStandby) showStandbyScreen();
    return;
  }

  // 3. Respons Validasi Transaksi dari Backend PHP/MySQL via Subscriber
  if (topic == topicResponse) {
    String txId     = doc["transaction_id"] | "";
    String uid      = doc["uid"]            | "";
    String status   = doc["status"]         | "error";
    String name     = doc["name"]           | "";
    int    telat    = doc["telat"]          | 0;
    float  srvMs    = doc["server_process_ms"] | 0.0f;
    bool   isReplay = doc["idempotent_replay"] | false;

    long rttMs = -1;
    bool matchedPending = waitingResponse && (txId == pendingTxId || pendingTxId.length() == 0);
    if (matchedPending) {
      rttMs = (long)(millis() - pendingTapMs);
      waitingResponse = false;
      pendingTxId = "";
    }

    int respWireBytes = estimateMqttWireBytes(topic, payload.length(), MQTT_QOS);
    uint32_t freeHeap = ESP.getFreeHeap();
    int32_t  rssi     = WiFi.RSSI();

    // Kirim telemetri perangkat ke backend sebelum buzzer blocking agar timestamp tetap akurat
    if (txId.length() > 0) {
      publishTelemetry(txId, rttMs, respWireBytes);
    }

    // Cetak baris CSV terstruktur untuk cross-check log serial peneliti
    Serial.printf("[BENCH] %s,%s,%s,%d,%ld,%.2f,%u,%ld\n",
                  txId.c_str(), uid.c_str(), status.c_str(), MQTT_QOS,
                  rttMs, srvMs, freeHeap, (long)rssi);

    // Abaikan bunyi/tampilan ulang jika respons merupakan replay idempoten yang sudah ditangani
    if (isReplay && !matchedPending) {
      return;
    }

    // Tampilkan hasil di LCD & bunyikan buzzer sesuai status
    if (status == "registered") {
      showLcd(telat ? "HADIR (TELAT)" : "PRESENSI OK", name.length() ? name : uid, 3000);
      beep(telat ? 2 : 1, 90, 70);
    } else if (status == "already_attended") {
      showLcd("SUDAH ABSEN", name.length() ? name : uid, 2500);
      beep(2, 60, 60);
    } else if (status == "not_allowed") {
      showLcd("AKSES DITOLAK", name.length() ? name : uid, 3000);
      beep(3, 120, 80);
    } else if (status == "unknown") {
      showLcd("KARTU BARU", uid, 3000);
      beep(2, 150, 80);
    } else {
      showLcd("GAGAL / ERROR", "Coba tap ulang", 2500);
      beep(3, 80, 60);
    }
  }
}

// ============================================================
// KONEKSI EMQX PUBLIC BROKER (DENGAN LWT & CLEAN SESSION)
// ============================================================
bool connectMqttBroker() {
  if (WiFi.status() != WL_CONNECTED) return false;

  // Daftarkan Last Will and Testament (LWT) sebelum connect
  String lwtPayload = String("{\"device_id\":\"") + DEVICE_ID + "\",\"status\":\"offline\",\"lwt\":true}";
  mqtt.setWill(topicStatus.c_str(), lwtPayload.c_str(), true, MQTT_QOS);
  mqtt.setOptions(MQTT_KEEPALIVE, MQTT_CLEAN_SESSION, 5000);

  String clientId = String("esp32_") + DEVICE_ID + "_" + String((uint32_t)(ESP.getEfuseMac() & 0xFFFF), HEX);
  Serial.printf("[MQTT] Menghubungkan ke %s:%d sebagai %s ...\n",
                MQTT_BROKER_HOST, MQTT_USE_TLS ? MQTT_TLS_PORT : MQTT_PORT, clientId.c_str());

  bool ok = false;
  if (strlen(MQTT_USERNAME) > 0) {
    ok = mqtt.connect(clientId.c_str(), MQTT_USERNAME, MQTT_PASSWORD);
  } else {
    ok = mqtt.connect(clientId.c_str());
  }

  if (!ok) {
    Serial.printf("[MQTT] Gagal connect, lastError=%d\n", mqtt.lastError());
    return false;
  }

  Serial.println("[MQTT] Terhubung ke EMQX Public Broker!");
  mqtt.subscribe(topicResponse, MQTT_QOS);
  mqtt.subscribe(topicConfigWildcard, MQTT_QOS);
  publishDeviceOnline();
  lastHeartbeatMs = millis();

  if (lcdIsStandby) showStandbyScreen();
  return true;
}

// ============================================================
// SINKRONISASI JAM NTP (WAJIB UNTUK TIMESTAMP t0 & t1 AKURAT)
// ============================================================
void syncNtpClock() {
  showLcd("Sinkronisasi NTP", "Menunggu waktu..", 0);
  configTime(GMT_OFFSET_SEC, DAYLIGHT_OFFSET, NTP_SERVER_1, NTP_SERVER_2, NTP_SERVER_3);

  unsigned long start = millis();
  while (getEpochMs() == 0 && (millis() - start) < 12000) {
    delay(250);
    Serial.print(".");
  }
  Serial.println();

  int64_t nowMs = getEpochMs();
  if (nowMs > 0) {
    Serial.printf("[NTP] Sinkronisasi berhasil. Epoch ms: %lld\n", (long long)nowMs);
  } else {
    Serial.println("[NTP] Peringatan: sinkronisasi NTP timeout, akan mencoba ulang di background.");
  }
}

// ============================================================
// SETUP
// ============================================================
void setup() {
  Serial.begin(115200);
  delay(200);
  Serial.println("\n====================================================");
  Serial.println("SISTEM PRESENSI HIMATIF 2026 - ESP32 + PN532 + EMQX");
  Serial.println("[BENCH_HEADER] transaction_id,card_uid,status,qos,esp_rtt_ms,server_ms,free_heap,rssi");
  Serial.println("====================================================");

  pinMode(BUZZER_PIN, OUTPUT);
  digitalWrite(BUZZER_PIN, LOW);
  pinMode(RESET_WIFI_PIN, INPUT_PULLUP);

  // Inisialisasi LCD 16x2 I2C (ESP32 default SDA=21, SCL=22)
  Wire.begin(21, 22);
  lcd.init();
  lcd.backlight();
  showLcd("HIMATIF PRESENSI", "ESP32 + MQTT...", 0);

  // Cek tombol BOOT (GPIO0) selama 3 detik untuk reset Wi-Fi manual
  bool resetWifi = false;
  if (digitalRead(RESET_WIFI_PIN) == LOW) {
    showLcd("Tahan BOOT 3 dtk", "Reset Wi-Fi...", 0);
    unsigned long holdStart = millis();
    while (digitalRead(RESET_WIFI_PIN) == LOW) {
      if (millis() - holdStart >= 3000) {
        resetWifi = true;
        break;
      }
      delay(50);
    }
  }

  // WiFiManager Captive Portal
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFiManager wm;
  if (resetWifi) {
    Serial.println("[WIFI] Reset kredensial Wi-Fi tersimpan...");
    wm.resetSettings();
    beep(2, 100, 100);
  }

  wm.setAPCallback([](WiFiManager* myWm) {
    showLcd("Setup WiFi di HP", AP_SSID, 0);
    Serial.printf("[WIFI] Portal AP aktif: %s\n", AP_SSID);
  });

  showLcd("Menghubungkan", "Wi-Fi...", 0);
  if (!wm.autoConnect(AP_SSID, AP_PASS)) {
    showLcd("Wi-Fi Gagal!", "Restarting...", 0);
    delay(2000);
    ESP.restart();
  }

  Serial.printf("[WIFI] Terhubung! IP: %s | RSSI: %d dBm\n",
                WiFi.localIP().toString().c_str(), WiFi.RSSI());

  // Sinkronisasi jam NTP sebelum koneksi MQTT & pencatatan t0/t1
  syncNtpClock();

  // Inisialisasi modul NFC PN532 (VSPI ESP32)
  SPI.begin(18, 19, 23, PN532_SS);
  nfc.begin();
  uint32_t versionData = nfc.getFirmwareVersion();
  if (!versionData) {
    Serial.println("[NFC] ERROR: Modul PN532 tidak terdeteksi! Periksa kabel SPI & switch.");
    showLcd("ERROR: PN532", "Cek kabel SPI!", 0);
    beep(4, 150, 100);
    while (true) {
      delay(1000);
    }
  }
  nfc.SAMConfig();
  Serial.printf("[NFC] PN532 siap (Firmware v%d.%d)\n",
                (versionData >> 16) & 0xFF, (versionData >> 8) & 0xFF);

  // Susun topik MQTT
  String prefix       = String(MQTT_TOPIC_PREFIX);
  topicTap            = prefix + "/tap";
  topicResponse       = prefix + "/response/" + DEVICE_ID;
  topicTelemetry      = prefix + "/metrics/telemetry";
  topicStatus         = prefix + "/device/" + DEVICE_ID + "/status";
  topicConfigWildcard = prefix + "/config/#";
  topicConfigSession  = prefix + "/config/session";
  topicConfigEvent    = prefix + "/config/event";

  // Inisialisasi klien MQTT
#if MQTT_USE_TLS
  #if MQTT_TLS_INSECURE
  netClient.setInsecure();
  #endif
  mqtt.begin(MQTT_BROKER_HOST, MQTT_TLS_PORT, netClient);
#else
  mqtt.begin(MQTT_BROKER_HOST, MQTT_PORT, netClient);
#endif
  mqtt.onMessage(onMqttMessage);

  showLcd("Menghubungkan", "EMQX Broker...", 0);
  connectMqttBroker();
  beep(1, 80, 0);
  showStandbyScreen();
}

// ============================================================
// LOOP UTAMA (NON-BLOCKING)
// ============================================================
void loop() {
  unsigned long nowMs = millis();

  // 1. Pastikan koneksi MQTT tetap aktif
  if (!mqtt.connected()) {
    if (nowMs - lastReconnectAttemptMs >= RECONNECT_INTERVAL_MS) {
      lastReconnectAttemptMs = nowMs;
      connectMqttBroker();
    }
  } else {
    mqtt.loop();
  }

  // 2. Heartbeat retained berkala (30 detik)
  if (mqtt.connected() && (nowMs - lastHeartbeatMs >= HEARTBEAT_INTERVAL_MS)) {
    lastHeartbeatMs = nowMs;
    publishDeviceOnline();
  }

  // 3. Timeout menunggu balasan server agar alat tidak macet
  if (waitingResponse && (nowMs - pendingTapMs >= RESPONSE_TIMEOUT_MS)) {
    Serial.printf("[TIMEOUT] Tidak ada respons backend untuk tx=%s\n", pendingTxId.c_str());
    waitingResponse = false;
    pendingTxId = "";
    showLcd("TIMEOUT SERVER", "Coba tap ulang", 2500);
    beep(3, 100, 80);
  }

  // 4. Kembalikan LCD ke tampilan standby setelah durasi pesan selesai (rollover-safe)
  if (!lcdIsStandby && lcdResetAtMs > 0 && (long)(nowMs - lcdResetAtMs) >= 0) {
    showStandbyScreen();
  }

  // 5. Baca kartu NFC PN532 (timeout 50 ms agar mqtt.loop() tetap sangat responsif)
  if (!waitingResponse) {
    uint8_t uidBuf[7] = {0};
    uint8_t uidLen = 0;

    if (nfc.readPassiveTargetID(PN532_MIFARE_ISO14443A, uidBuf, &uidLen, 50)) {
      // Catat t0 SEGERA setelah kartu berhasil terbaca oleh PN532
      int64_t t0Ms = getEpochMs();
      unsigned long tapStartMillis = millis();
      String uidHex = uidToHex(uidBuf, uidLen);

      // Debounce agar kartu yang sama tidak memicu tap bertubi-tubi dalam 1.5 detik
      if (uidHex == lastTapUid && (tapStartMillis - lastTapMillis) < DEBOUNCE_MS) {
        return;
      }
      lastTapUid    = uidHex;
      lastTapMillis = tapStartMillis;

      if (!mqtt.connected()) {
        showLcd("MQTT TERPUTUS", "Menyambung...", 2000);
        beep(3, 80, 60);
        return;
      }

      String txId = generateTransactionId(t0Ms);

      // Siapkan payload JSON sesuai spesifikasi AGENTS.md §2 SEBELUM feedback buzzer/LCD
      // agar delay buzzer (~40ms) dan I2C LCD tidak menambah latensi buatan pada t1/t4
      int64_t t1Ms = getEpochMs();
      JsonDocument doc;
      doc["transaction_id"]               = txId;
      doc["card_uid"]                     = uidHex;
      doc["device_id"]                    = DEVICE_ID;
      doc["session_id"]                   = activeSessionId;
      doc["timestamp_tap"]                = t0Ms;
      doc["timestamp_publish_or_request"] = t1Ms;
      doc["qos"]                          = MQTT_QOS;
      doc["free_heap"]                    = (uint32_t)ESP.getFreeHeap();
      doc["rssi"]                         = WiFi.RSSI();

      String payloadStr;
      serializeJson(doc, payloadStr);

      // Publish ke EMQX Public Broker (PUBACK TIDAK dipakai sebagai akhir transaksi!)
      bool published = mqtt.publish(topicTap, payloadStr, false, MQTT_QOS);
      if (published) {
        pendingTxId     = txId;
        pendingUid      = uidHex;
        pendingTapMs    = tapStartMillis;
        waitingResponse = true;
        showLcd("Memproses...", uidHex, 0);
        beep(1, 40, 0); // feedback singkat tanda kartu terbaca & terkirim
        Serial.printf("[PUB] tx=%s uid=%s bytes=%u qos=%d t0=%lld t1=%lld\n",
                      txId.c_str(), uidHex.c_str(), (unsigned int)payloadStr.length(),
                      MQTT_QOS, (long long)t0Ms, (long long)t1Ms);
      } else {
        Serial.printf("[PUB] Gagal publish tx=%s (lastError=%d)\n", txId.c_str(), mqtt.lastError());
        showLcd("GAGAL PUBLISH", "Cek koneksi!", 2500);
        beep(3, 100, 80);
      }
    }
  }
}
