/*
 * ============================================================
 * SISTEM PRESENSI MAHASISWA - WIFI MANAGER & EMQX CLOUD MQTT
 * Hardware : ESP8266 Lolin (NodeMCU v3)
 * NFC      : PN532 (Mode SPI)
 * Display  : LCD 16x2 I2C
 * Buzzer   : Aktif/Pasif kecil (D8 / GPIO15)
 * Broker   : EMQX Cloud Serverless (TLS Port 8883)
 * Fitur    : WiFiManager Captive Portal (Setup Wi-Fi via HP)
 * ============================================================
 *
 * LIBRARY WAJIB (Install lewat Arduino Library Manager):
 *   1. WiFiManager       (oleh tzapu / tablatronix)
 *   2. Adafruit PN532    (oleh Adafruit)
 *   3. LiquidCrystal I2C (oleh Frank de Brabander)
 *   4. MQTT              (oleh Joel Gaehwiler / 256dpi/arduino-mqtt)
 *   5. ArduinoJson       (versi 7.x oleh Benoit Blanchon)
 *
 * WIRING AMAN (ANTI GAGAL BOOT - IDENTIK DENGAN VERSI FIREBASE):
 *   PN532 VCC  -> 3.3V (pin 3V3 di NodeMCU - BUKAN 5V!)
 *   PN532 GND  -> GND
 *   PN532 SCK  -> D5 (GPIO14)
 *   PN532 MISO -> D6 (GPIO12)
 *   PN532 MOSI -> D7 (GPIO13)
 *   PN532 SS   -> D0 (GPIO16)  <-- Agar ESP bisa booting normal
 *   PN532 RSTO -> Kosongkan
 *
 *   LCD VCC    -> VIN (5V dari adaptor)
 *   LCD GND    -> GND
 *   LCD SDA    -> D2 (GPIO4)
 *   LCD SCL    -> D1 (GPIO5)
 *
 *   Buzzer +   -> D8 (GPIO15)
 *   Buzzer -   -> GND
 *
 *   Tombol Reset Wi-Fi Manual: Tombol "FLASH" bawaan di board NodeMCU (GPIO0)
 * ============================================================
 */

#include <Arduino.h>
#include <time.h>
#include <ESP8266WiFi.h>
#include <WiFiClientSecure.h>
#include <DNSServer.h>
#include <ESP8266WebServer.h>
#include <WiFiManager.h>          // Library: "WiFiManager" oleh tzapu / tablatronix
#include <SPI.h>
#include <Adafruit_PN532.h>
#include <Wire.h>
#include <LiquidCrystal_I2C.h>
#include <MQTT.h>                 // Library: "MQTT" oleh Joel Gaehwiler (256dpi/arduino-mqtt)
#include <ArduinoJson.h>          // Library: "ArduinoJson" v7

// ============================================================
// KONFIGURASI BROKER EMQX CLOUD SERVERLESS
// ============================================================
#define MQTT_HOST          "y03dca09.ala.asia-southeast1.emqxsl.com"
#define MQTT_PORT          8883
#define MQTT_USER          "GANTI_USERNAME_ESP8266"
#define MQTT_PASS          "GANTI_PASSWORD_ESP8266"
#define MQTT_TOPIC_PREFIX  "himatif/presensi"
#define DEVICE_ID          "esp8266-1"

// Level QoS untuk publish tap & subscribe respons (ubah ke 0 atau 1 untuk uji benchmark)
#define MQTT_QOS           1

// Set ke true setelah menempel isi file emqxsl-ca.crt di bawah untuk TLS pinning ketat
#define USE_CA_CERT        false

#if USE_CA_CERT
// Tempel sertifikat Root CA dari EMQX Cloud Console (Overview -> Download CA -> emqxsl-ca.crt)
static const char EMQX_ROOT_CA[] PROGMEM = R"EOF(
-----BEGIN CERTIFICATE-----
GANTI_DENGAN_ISI_FILE_EMQXSL_CA_CRT_DARI_EMQX_CLOUD_CONSOLE
-----END CERTIFICATE-----
)EOF";
BearSSL::X509List cert(EMQX_ROOT_CA);
#endif

// Konfigurasi Nama Hotspot AP untuk Setup WiFi via HP
#define AP_SSID            "HIMATIF-Presensi"
#define AP_PASS            "himatif123"

// ============================================================
// KONFIGURASI PIN (IDENTIK DENGAN VERSI FIREBASE)
// ============================================================
#define PN532_SS     16   // D0 (GPIO16)
#define BUZZER_PIN   15   // D8 (GPIO15)
#define TRIGGER_PIN  0    // D3 (GPIO0) - Tombol FLASH di board NodeMCU

// LCD I2C
#define LCD_ADDR  0x27
#define LCD_COLS  16
#define LCD_ROWS   2

// ============================================================
// INISIALISASI OBJEK
// ============================================================
Adafruit_PN532    nfc(PN532_SS);
LiquidCrystal_I2C lcd(LCD_ADDR, LCD_COLS, LCD_ROWS);

WiFiClientSecure  net;
MQTTClient        mqtt(1024); // Buffer 1024 byte agar payload JSON respons panjang tidak terpotong

// ============================================================
// TOPIK MQTT (DIINISIALISASI DI SETUP AGAR POINTER LWT PERSISTEN)
// ============================================================
String topicStatus;
String topicTap;
String topicResponse;
String topicConfigSession;
String topicConfigEvent;
String topicMetricsRtt;
String lwtPayload;

// ============================================================
// VARIABEL GLOBAL
// ============================================================
unsigned long lastDebounce   = 0;
const long    DEBOUNCE_DELAY = 1500;
String        lastUID        = "";

// Cache sesi & acara aktif (diperbarui instan via MQTT Retained Message, tanpa polling 4 detik)
String cachedSessionId      = "sesi_1";
String cachedSessionName    = "Sesi 1";
String cachedSessionStatus  = "aktif"; // "aktif" atau "nonaktif"
String cachedEventId        = "";
String cachedEventName      = "";
String cachedTargetAudience = "committee_only";

// Heartbeat & Reconnect non-blocking
unsigned long       lastHeartbeat           = 0;
const unsigned long HEARTBEAT_INTERVAL      = 30000; // 30 detik
unsigned long       lastMqttReconnectAttempt = 0;
const unsigned long MQTT_RECONNECT_INTERVAL = 3000;  // 3 detik

// Pelacakan request-response & pengukuran RTT benchmark
unsigned long       reqCounter          = 0;
unsigned long       pendingReqId        = 0;
String              pendingUid          = "";
unsigned long       tapStartMs          = 0;
bool                waitingResponse     = false;
const unsigned long RESPONSE_TIMEOUT_MS = 5000;

struct PendingTapResponse {
  bool          ready;
  unsigned long reqId;
  unsigned long rttMs;
  float         serverMs;
  uint32_t      freeHeap;
  int32_t       rssi;
  String        status;
  String        uid;
  String        name;
  String        nim;
  String        role;
  String        sessionId;
  String        sessionName;
  String        eventName;
  bool          telat;
  String        waktu;
  String        message;
};
PendingTapResponse pendingResp = {false, 0, 0, 0.0f, 0, 0, "", "", "", "", "", "", "", "", false, "", ""};

// STATE MACHINE LCD (NON-BLOCKING & ANTI-FLICKER)
unsigned long lcdResetTime    = 0;
bool          isLcdStandby    = true;
int           lcdPhase        = 0; // 0=Standby/Wait, 1=Screen1, 2=Screen2
String        pendingLcdLine1 = "";
String        pendingLcdLine2 = "";
unsigned long lastStandbyTick = 0;
int           standbySubPhase = 0;

// ============================================================
// KARAKTER KUSTOM LCD (CGRAM 5x8)
// ============================================================
byte iconCheck[8] = {
  B00000, B00001, B00011, B10110,
  B11100, B01000, B00000, B00000
};
byte iconCard[8] = {
  B11111, B10001, B11111, B10101,
  B10001, B11111, B00000, B00000
};
byte iconWifi[8] = {
  B00000, B01110, B10001, B00100,
  B01010, B00000, B00100, B00000
};
byte iconClock[8] = {
  B00000, B01110, B10101, B10111,
  B10001, B01110, B00000, B00000
};

// ============================================================
// BUZZER - MANUAL PWM (Anti-Interference)
// ============================================================
void playTone(int freq, int durationMs) {
  if (freq <= 0) { delay(durationMs); return; }
  long halfPeriod  = 500000L / freq;
  int  cyclesChunk = max(1, (int)(2000L / max(1L, 2 * halfPeriod)));
  int  totalCycles = (long)freq * durationMs / 1000;
  int  done        = 0;

  while (done < totalCycles) {
    int batch = min(cyclesChunk, totalCycles - done);
    noInterrupts();
    for (int i = 0; i < batch; i++) {
      digitalWrite(BUZZER_PIN, HIGH);
      delayMicroseconds(halfPeriod);
      digitalWrite(BUZZER_PIN, LOW);
      delayMicroseconds(halfPeriod);
    }
    interrupts();
    done += batch;
    yield(); // Mencegah reset Software Watchdog Timer ESP8266
  }
  digitalWrite(BUZZER_PIN, LOW);
}

void buzzSuccess()   { playTone(2700, 150); }
void buzzConnected() { playTone(3200, 100); delay(50); playTone(2500, 100); delay(50); playTone(2700, 80); delay(30); playTone(3500, 300); }
void buzzNotice()    { playTone(2500, 100); delay(60); playTone(3100, 140); }
void buzzUnknown()   { playTone(1800, 120); delay(60); playTone(1800, 120); }
void buzzAlready()   { playTone(2700, 70); delay(60); playTone(2700, 70); delay(60); playTone(2700, 70); }
void buzzError()     { playTone(400, 120); delay(60); playTone(400, 120); delay(60); playTone(250, 500); }

// Buzzer TELAT: sirine nada ganda peringatan keras (5 siklus ~2.5 detik)
void buzzLate() {
  for (int i = 0; i < 5; i++) {
    playTone(2200, 180);
    delay(60);
    playTone(3200, 180);
    delay(60);
    yield();
  }
}

// ============================================================
// LCD HELPER (ANTI-FLICKER & BUFFER 16 KARAKTER)
// ============================================================
char lastLcdBuf1[17] = "";
char lastLcdBuf2[17] = "";

void lcdForceClear() {
  lcd.clear();
  lastLcdBuf1[0] = '\0';
  lastLcdBuf2[0] = '\0';
}

void lcdPrint(const char* baris1, const char* baris2 = "") {
  char buf1[17], buf2[17];
  int len1 = baris1 ? strlen(baris1) : 0;
  for (int i = 0; i < 16; i++) buf1[i] = (i < len1) ? baris1[i] : ' ';
  buf1[16] = '\0';
  int len2 = baris2 ? strlen(baris2) : 0;
  for (int i = 0; i < 16; i++) buf2[i] = (i < len2) ? baris2[i] : ' ';
  buf2[16] = '\0';

  if (strcmp(lastLcdBuf1, buf1) != 0) {
    lcd.setCursor(0, 0); lcd.print(buf1);
    strcpy(lastLcdBuf1, buf1);
  }
  if (strcmp(lastLcdBuf2, buf2) != 0) {
    lcd.setCursor(0, 1); lcd.print(buf2);
    strcpy(lastLcdBuf2, buf2);
  }
}

// Helper teks rata tengah (Center text) untuk layar 16 kolom
String centerText(String text, int width = 16) {
  if ((int)text.length() >= width) return text.substring(0, width);
  int pad = (width - (int)text.length()) / 2;
  String out = "";
  for (int i = 0; i < pad; i++) out += " ";
  out += text;
  while ((int)out.length() < width) out += " ";
  return out;
}

// Format nama mahasiswa agar rapi di layar LCD 14 kolom (sisakan ruang icon)
String formatNamaLCD(String fullName) {
  fullName.trim();
  if (fullName.length() <= 14) return fullName;

  String lower = fullName;
  lower.toLowerCase();
  if (lower.startsWith("muhammad ")) {
    fullName = "M. " + fullName.substring(9);
  } else if (lower.startsWith("muh. ")) {
    fullName = "M. " + fullName.substring(5);
  } else if (lower.startsWith("mochamad ")) {
    fullName = "M. " + fullName.substring(9);
  } else if (lower.startsWith("ahmad ")) {
    fullName = "Ah. " + fullName.substring(6);
  }

  if (fullName.length() <= 14) return fullName;

  int lastSpace = fullName.substring(0, 15).lastIndexOf(' ');
  if (lastSpace > 4) return fullName.substring(0, lastSpace);
  return fullName.substring(0, 14);
}

// Format nama sesi ramah LCD 16 kolom
String formatSesiLCD(String id, String rawName) {
  if (id == "sesi_1") return "Sesi 1";
  if (id == "sesi_2") return "Sesi 2";
  if (id == "sesi_3") return "Sesi 3";
  if (rawName.length() > 16) return rawName.substring(0, 16);
  return rawName;
}

// Update layar standby dinamis (Jam NTP live + info sesi bergantian)
void updateStandbyScreen() {
  if (!isLcdStandby) return;

  time_t now = time(nullptr);
  struct tm* ptm = localtime(&now);
  bool ntpReady = (ptm && ptm->tm_year > 100);

  char line1[17];
  if (ntpReady) {
    snprintf(line1, sizeof(line1), "HIMATIF    %02d:%02d", ptm->tm_hour, ptm->tm_min);
  } else {
    snprintf(line1, sizeof(line1), "PRESENSI HIMATIF");
  }

  char line2[17];
  if (!mqtt.connected()) {
    snprintf(line2, sizeof(line2), "MQTT RECONNECT..");
  } else if (standbySubPhase == 0) {
    if (cachedSessionStatus == "nonaktif") {
      snprintf(line2, sizeof(line2), "! MODE TELAT !  ");
    } else {
      snprintf(line2, sizeof(line2), "\x02 TAP PANITIA >>");
    }
  } else {
    String s = formatSesiLCD(cachedSessionId, cachedSessionName);
    if (cachedSessionStatus == "nonaktif") {
      s += " (TLT)";
    }
    if (s.length() > 14) s = s.substring(0, 14);
    snprintf(line2, sizeof(line2), "\x02 %s", s.c_str());
  }
  lcdPrint(line1, line2);
}

// Tampilan layar siap / standby
void tampilkanStandby() {
  isLcdStandby = true;
  lcdPhase = 0;
  standbySubPhase = 0;
  updateStandbyScreen();
}

// Callback dipanggil jika ESP masuk mode Access Point (menunggu panitia setting Wi-Fi)
void configModeCallback(WiFiManager *myWiFiManager) {
  Serial.println("\n[WiFiManager] Gagal konek ke Wi-Fi tersimpan.");
  Serial.println("[WiFiManager] Masuk Mode Access Point (AP)!");
  Serial.print("[WiFiManager] Hubungkan HP ke Wi-Fi: ");
  Serial.println(myWiFiManager->getConfigPortalSSID());
  Serial.print("[WiFiManager] IP Portal: ");
  Serial.println(WiFi.softAPIP());

  lcdPrint("Setup WiFi di HP", centerText(AP_SSID).c_str());
  buzzNotice();
}

// ============================================================
// KONEKSI WIFI MANAGER (Auto-Connect & Captive Portal)
// ============================================================
void setupWiFi() {
  lcdPrint("\x03 Cari Wi-Fi...", "Menghubungkan...");
  Serial.println("\n[WiFiManager] Mencoba menyambung ke Wi-Fi...");

  WiFi.mode(WIFI_STA);
  WiFi.disconnect();
  delay(100);

  WiFiManager wm;
  wm.setAPCallback(configModeCallback);
  wm.setConfigPortalTimeout(180);
  wm.setConnectTimeout(10);
  wm.setTitle("HIMATIF UMS - Setup Presensi");

  std::vector<const char *> menu = {"wifi", "info", "sep", "restart"};
  wm.setMenu(menu);

  bool res = wm.autoConnect(AP_SSID, AP_PASS);

  if (!res) {
    Serial.println("[WiFiManager] Timeout atau Gagal Konek. Restarting...");
    lcdPrint("\x03 WiFi Gagal!  ", "Restarting...   ");
    buzzError();
    delay(2000);
    ESP.restart();
  }

  String ipESP = WiFi.localIP().toString();
  Serial.println("\n[WiFi] Terhubung! IP: " + ipESP);
  lcdPrint("\x03 WiFi Terhubung", centerText(ipESP).c_str());

  // Sinkronisasi Waktu NTP (WIB: UTC+7 = 7 * 3600)
  configTime(7 * 3600, 0, "pool.ntp.org", "time.google.com");
  Serial.println("[NTP] Memulai sinkronisasi waktu Internet (WIB)...");

  delay(600);
}

// ============================================================
// PUBLIKASI STATUS ONLINE / HEARTBEAT (RETAINED, QOS 1)
// ============================================================
void publishDeviceStatus() {
  if (!mqtt.connected()) return;

  JsonDocument doc;
  doc["status"]    = "online";
  doc["device_id"] = DEVICE_ID;
  doc["ip"]        = WiFi.localIP().toString();
  doc["rssi"]      = WiFi.RSSI();
  doc["heap"]      = ESP.getFreeHeap();
  doc["uptime"]    = millis() / 1000;

  String payload;
  serializeJson(doc, payload);

  if (mqtt.publish(topicStatus, payload, true, 1)) {
    lastHeartbeat = millis();
    Serial.println("[HEARTBEAT] Status online dikirim ke EMQX: " + payload);
  }
}

// ============================================================
// KONEKSI KE BROKER EMQX CLOUD (LWT + SUBSCRIPTIONS)
// ============================================================
bool connectMqtt() {
  if (WiFi.status() != WL_CONNECTED) return false;

  Serial.print("[MQTT] Menghubungkan ke ");
  Serial.print(MQTT_HOST);
  Serial.print(":");
  Serial.println(MQTT_PORT);

  // Pasang LWT sebelum connect() agar status offline otomatis terbit saat putus mendadak
  mqtt.setWill(topicStatus.c_str(), lwtPayload.c_str(), true, 1);

  String clientId = String("himatif_") + DEVICE_ID + "_" + String(ESP.getChipId(), HEX);
  if (!mqtt.connect(clientId.c_str(), MQTT_USER, MQTT_PASS)) {
    Serial.print("[MQTT] Gagal konek, kode=");
    Serial.println(mqtt.lastError());
    return false;
  }

  Serial.println("[MQTT] Terhubung ke EMQX Cloud!");

  mqtt.subscribe(topicResponse.c_str(), MQTT_QOS);
  mqtt.subscribe(topicConfigSession.c_str(), 1);
  mqtt.subscribe(topicConfigEvent.c_str(), 1);

  publishDeviceStatus();
  return true;
}

// ============================================================
// CALLBACK PESAN MQTT MASUK
// ============================================================
void onMqttMessage(String &topic, String &payload) {
  JsonDocument doc;
  DeserializationError err = deserializeJson(doc, payload);
  if (err) {
    Serial.println("[MQTT] Gagal parse JSON pada topik " + topic + ": " + String(err.c_str()));
    return;
  }

  // 1. Pembaruan sesi aktif (Retained push instan)
  if (topic == topicConfigSession) {
    String id     = doc["id"] | "";
    String name   = doc["name"] | "";
    String status = doc["status"] | "";
    if (id.length() > 0 && id != "null") cachedSessionId = id;
    if (name.length() > 0 && name != "null") cachedSessionName = name;
    if (status == "aktif" || status == "nonaktif") cachedSessionStatus = status;

    Serial.println("[CONFIG] Sesi diperbarui instan: " + cachedSessionName + " (" + cachedSessionStatus + ")");
    if (isLcdStandby) updateStandbyScreen();
    return;
  }

  // 2. Pembaruan acara aktif (Retained push instan)
  if (topic == topicConfigEvent) {
    if (!doc["id"].isNull()) {
      String evId = doc["id"].as<String>();
      cachedEventId = (evId == "0" || evId == "null") ? "" : evId;
    }
    if (!doc["name"].isNull()) {
      String evName = doc["name"] | "";
      cachedEventName = (evName == "null") ? "" : evName;
    }
    if (!doc["target_audience"].isNull()) {
      String audience = doc["target_audience"] | "";
      if (audience.length() > 0 && audience != "null") cachedTargetAudience = audience;
    }

    Serial.println("[CONFIG] Acara diperbarui instan: " + (cachedEventName.length() > 0 ? cachedEventName : "(Tidak ada)"));
    return;
  }

  // 3. Respons hasil validasi tap dari server PHP melalui EMQX
  if (topic == topicResponse) {
    unsigned long reqId = doc["req_id"] | 0UL;
    if (!waitingResponse || (reqId != 0 && reqId != pendingReqId)) {
      return;
    }

    // Catat RTT segera saat paket diterima sebelum aksi LCD/buzzer berjalan
    pendingResp.rttMs       = millis() - tapStartMs;
    waitingResponse         = false;
    pendingResp.reqId       = (reqId != 0) ? reqId : pendingReqId;
    pendingResp.serverMs    = doc["server_ms"] | 0.0f;
    pendingResp.freeHeap    = ESP.getFreeHeap();
    pendingResp.rssi        = WiFi.RSSI();
    const char* respUid     = doc["uid"] | "";
    const char* respSessId  = doc["session_id"] | "";
    const char* respSessNm  = doc["session"] | "";
    const char* respEventNm = doc["event_name"] | "";

    pendingResp.status      = String(doc["status"] | "");
    pendingResp.uid         = (respUid[0] != '\0') ? String(respUid) : pendingUid;
    pendingResp.name        = String(doc["name"] | "");
    pendingResp.nim         = String(doc["nim"] | "");
    pendingResp.role        = String(doc["role"] | "");
    pendingResp.sessionId   = (respSessId[0] != '\0') ? String(respSessId) : cachedSessionId;
    pendingResp.sessionName = (respSessNm[0] != '\0') ? String(respSessNm) : cachedSessionName;
    pendingResp.eventName   = (respEventNm[0] != '\0') ? String(respEventNm) : cachedEventName;
    pendingResp.telat       = doc["telat"] | false;
    pendingResp.waktu       = String(doc["waktu"] | "");
    pendingResp.message     = String(doc["message"] | "");
    pendingResp.ready       = true;
  }
}

// ============================================================
// TAMPILKAN RESPONS TAP DI LCD, BUZZER, & KIRIM TELEMETRI RTT
// ============================================================
void handlePendingTapResponse() {
  if (!pendingResp.ready) return;
  pendingResp.ready = false;

  // 1. Cetak baris CSV benchmark di Serial Monitor
  Serial.printf("[BENCH] %lu,%s,%s,%d,%lu,%.2f,%lu,%ld\n",
                pendingResp.reqId,
                pendingResp.uid.c_str(),
                pendingResp.status.c_str(),
                MQTT_QOS,
                pendingResp.rttMs,
                pendingResp.serverMs,
                (unsigned long)pendingResp.freeHeap,
                (long)pendingResp.rssi);

  // 2. Publikasikan telemetri RTT ke EMQX (QoS 0, non-retained)
  if (mqtt.connected()) {
    JsonDocument rttDoc;
    rttDoc["req_id"]    = pendingResp.reqId;
    rttDoc["device_id"] = DEVICE_ID;
    rttDoc["rtt_ms"]    = pendingResp.rttMs;
    rttDoc["heap"]      = pendingResp.freeHeap;

    String rttPayload;
    serializeJson(rttDoc, rttPayload);
    mqtt.publish(topicMetricsRtt, rttPayload, false, 0);
  }

  String namaDisplay = formatNamaLCD(pendingResp.name);
  String sesiFormat  = formatSesiLCD(pendingResp.sessionId, pendingResp.sessionName);

  // 3. Render LCD & bunyikan buzzer persis seperti versi Firebase
  if (pendingResp.status == "unknown") {
    Serial.println("[NEW] Kartu belum terdaftar. UID: " + pendingResp.uid);
    buzzUnknown();
    lcdPrint("BELUM TERDAFTAR!", centerText("UID: " + pendingResp.uid).c_str());

    pendingLcdLine1 = "KARTU BARU/ASING";
    pendingLcdLine2 = "Daftar ke Admin ";
    isLcdStandby = false;
    lcdPhase = 2;
    lcdResetTime = millis() + 1800;
    return;
  }

  if (pendingResp.status == "not_allowed") {
    Serial.println("[DITOLAK] " + pendingResp.message + " (" + pendingResp.uid + ")");
    buzzError();

    String subMsg = pendingResp.message;
    subMsg.trim();
    if (subMsg.startsWith("Akses Ditolak:")) {
      subMsg = subMsg.substring(14);
      subMsg.trim();
    }
    if (subMsg.length() == 0) subMsg = "Akses Terbatas";
    if (subMsg.length() > 16) subMsg = subMsg.substring(0, 16);

    lcdPrint(centerText("AKSES DITOLAK!").c_str(), centerText(subMsg).c_str());

    pendingLcdLine1 = centerText(namaDisplay.length() > 0 ? namaDisplay : pendingResp.uid);
    pendingLcdLine2 = centerText("Akses Terbatas");
    isLcdStandby = false;
    lcdPhase = 2;
    lcdResetTime = millis() + 1800;
    return;
  }

  if (pendingResp.status == "already_attended") {
    Serial.println("[INFO] Kartu sudah absen di " + pendingResp.sessionName + ": " + pendingResp.name);
    buzzAlready();
    lcdPrint(centerText(namaDisplay).c_str(), " ! SUDAH ABSEN !");

    pendingLcdLine1 = centerText(sesiFormat);
    pendingLcdLine2 = centerText("\x01 Data Tercatat");
    isLcdStandby = false;
    lcdPhase = 2;
    lcdResetTime = millis() + 1200;
    return;
  }

  if (pendingResp.status == "registered") {
    if (pendingResp.telat) {
      Serial.println("[TELAT] Presensi telat: " + pendingResp.name);
      lcdPrint(centerText(namaDisplay).c_str(), "!! ANDA TELAT !!");
      buzzLate();
    } else {
      Serial.println("[OK] Absen Berhasil (" + pendingResp.sessionName + "): " + pendingResp.name);
      buzzSuccess();
    }

    String line1Hadir = "\x01 " + namaDisplay;
    if (line1Hadir.length() > 16) line1Hadir = line1Hadir.substring(0, 16);

    String statusHadir;
    if (pendingResp.telat) {
      statusHadir = (pendingResp.waktu.length() > 0)
        ? ("TELAT \x04 " + pendingResp.waktu + " WIB")
        : "TELAT TERCATAT! ";
    } else {
      statusHadir = (pendingResp.waktu.length() > 0)
        ? ("HADIR \x04 " + pendingResp.waktu + " WIB")
        : "ABSEN BERHASIL!";
    }
    if (statusHadir.length() > 16) {
      statusHadir = pendingResp.telat
        ? ("TELAT \x04 " + pendingResp.waktu)
        : ("HADIR \x04 " + pendingResp.waktu);
    }
    lcdPrint(centerText(line1Hadir).c_str(), centerText(statusHadir).c_str());

    String barisDua = (pendingResp.role.length() > 0)
      ? pendingResp.role
      : ((pendingResp.nim.length() > 0) ? ("NIM: " + pendingResp.nim) : " TERIMA KASIH! ");
    if (barisDua.length() > 16) barisDua = barisDua.substring(0, 16);

    pendingLcdLine1 = centerText(sesiFormat);
    pendingLcdLine2 = centerText(barisDua);
    isLcdStandby = false;
    lcdPhase = 2;
    lcdResetTime = millis() + 1300;
    return;
  }

  // Fallback jika server mengirim status tak terduga
  buzzError();
  lcdPrint("RESPON ERROR!   ", centerText(pendingResp.status.length() > 0 ? pendingResp.status : "Coba Lagi").c_str());
  isLcdStandby = false;
  lcdPhase = 1;
  lcdResetTime = millis() + 1500;
}

// ============================================================
// BACA UID KARTU PN532
// ============================================================
String bacaKartu() {
  uint8_t uid[12];
  uint8_t panjangUID = 0;

  if (!nfc.readPassiveTargetID(PN532_MIFARE_ISO14443A, uid, &panjangUID, 150)) {
    return "";
  }

  if (panjangUID == 0 || panjangUID > 10) {
    return "";
  }

  String uidStr = "";
  for (uint8_t i = 0; i < panjangUID; i++) {
    if (uid[i] < 0x10) uidStr += "0";
    uidStr += String(uid[i], HEX);
  }
  uidStr.toUpperCase();
  return uidStr;
}

// ============================================================
// PROSES TAP KARTU KE BROKER EMQX MQTT
// ============================================================
void prosesTapKartu(String uid) {
  if (waitingResponse) {
    return;
  }

  if (WiFi.status() != WL_CONNECTED) {
    lcdPrint("\x03 WIFI PUTUS!  ", "Menghubungkan...");
    setupWiFi();
    tampilkanStandby();
    return;
  }

  if (!mqtt.connected()) {
    Serial.println("[MQTT] Broker belum terhubung, tap dibatalkan.");
    buzzError();
    lcdPrint("GAGAL KIRIM MQTT", "Broker Terputus ");
    isLcdStandby = false;
    lcdPhase = 1;
    lcdResetTime = millis() + 1500;
    return;
  }

  reqCounter++;
  pendingReqId    = reqCounter;
  pendingUid      = uid;
  waitingResponse = true;

  // Tahan layar standby sampai respons diterima atau timeout 5 detik
  isLcdStandby = false;
  lcdPhase = 0;
  lcdPrint("\x02 MEMBACA KARTU", centerText("UID: " + uid).c_str());

  JsonDocument doc;
  doc["device_id"] = DEVICE_ID;
  doc["uid"]       = uid;
  doc["req_id"]    = pendingReqId;
  doc["ts_esp"]    = (long)time(nullptr);
  doc["heap"]      = ESP.getFreeHeap();
  doc["rssi"]      = WiFi.RSSI();
  doc["qos"]       = MQTT_QOS;

  String payload;
  serializeJson(doc, payload);

  Serial.println("[MQTT] Mengirim tap req_id=" + String(pendingReqId) + " -> " + payload);

  tapStartMs = millis();
  if (!mqtt.publish(topicTap, payload, false, MQTT_QOS)) {
    waitingResponse = false;
    Serial.println("[MQTT] Gagal publish tap ke EMQX!");
    buzzError();
    lcdPrint("GAGAL KIRIM MQTT", "Coba Tap Ulang  ");
    isLcdStandby = false;
    lcdPhase = 1;
    lcdResetTime = millis() + 1500;
  }
}

// ============================================================
// SETUP
// ============================================================
void setup() {
  Serial.begin(115200);

  // Matikan buzzer secara paksa saat boot
  pinMode(BUZZER_PIN, OUTPUT);
  digitalWrite(BUZZER_PIN, LOW);

  // Inisialisasi LCD
  Wire.begin(4, 5); // SDA = D2, SCL = D1
  lcd.init();
  lcd.backlight();

  // Daftarkan karakter kustom ke CGRAM LCD
  lcd.createChar(1, iconCheck);
  lcd.createChar(2, iconCard);
  lcd.createChar(3, iconWifi);
  lcd.createChar(4, iconClock);

  lcdForceClear();
  lcdPrint("PRESENSI HIMATIF", "Mode EMQX MQTT..");

  // Inisialisasi Pin Tombol FLASH NodeMCU (GPIO0)
  pinMode(TRIGGER_PIN, INPUT_PULLUP);

  // Deteksi jika tombol FLASH ditekan saat alat baru menyala -> Paksa Reset Wi-Fi
  if (digitalRead(TRIGGER_PIN) == LOW) {
    lcdPrint("Reset Wi-Fi?", "Tahan 3 Detik...");
    delay(3000);
    if (digitalRead(TRIGGER_PIN) == LOW) {
      lcdPrint("Wi-Fi Direset!", "Masuk Setup HP..");
      buzzNotice();
      WiFiManager wm;
      wm.resetSettings();
      delay(1500);
    }
  }

  // Inisialisasi RFID PN532
  SPI.begin();
  nfc.begin();

  uint32_t firmwareVersion = nfc.getFirmwareVersion();
  if (!firmwareVersion) {
    lcdPrint("PN532 ERROR!", "Cek Kabel SPI!");
    buzzError();
    delay(5000);
    ESP.restart();
  }

  nfc.SAMConfig();

  // Koneksi Wi-Fi via WiFiManager (Auto-connect atau Captive Portal)
  setupWiFi();

  // Siapkan string topik & payload LWT sebelum koneksi MQTT
  String prefix      = String(MQTT_TOPIC_PREFIX);
  topicStatus        = prefix + "/device/" + String(DEVICE_ID) + "/status";
  topicTap           = prefix + "/tap";
  topicResponse      = prefix + "/response/" + String(DEVICE_ID);
  topicConfigSession = prefix + "/config/session";
  topicConfigEvent   = prefix + "/config/event";
  topicMetricsRtt    = prefix + "/metrics/rtt";

  JsonDocument lwtDoc;
  lwtDoc["status"]    = "offline";
  lwtDoc["device_id"] = DEVICE_ID;
  serializeJson(lwtDoc, lwtPayload);

  // Konfigurasi TLS BearSSL
#if USE_CA_CERT
  // Validasi sertifikat CA membutuhkan waktu NTP agar pemeriksaan expiry berhasil
  lcdPrint("Sinkron NTP...", "Validasi TLS CA ");
  Serial.print("[NTP] Menunggu sinkronisasi waktu untuk TLS CA");
  unsigned long ntpStart = millis();
  while (time(nullptr) < 1700000000L && (millis() - ntpStart) < 15000) {
    delay(250);
    yield();
    Serial.print(".");
  }
  Serial.println();
  net.setTrustAnchors(&cert);
#else
  net.setInsecure();
#endif

  // Inisialisasi klien EMQX MQTT
  mqtt.begin(MQTT_HOST, MQTT_PORT, net);
  mqtt.setOptions(30, true, 5000); // keepAlive 30s, cleanSession true, timeout 5s
  mqtt.onMessage(onMqttMessage);

  lcdPrint("Koneksi EMQX...", "TLS Port 8883   ");
  bool connected = connectMqtt();
  lastMqttReconnectAttempt = millis();

  Serial.println("[BENCH_HEADER] req_id,uid,status,qos,rtt_ms,server_ms,free_heap,rssi");

  tampilkanStandby();
  if (connected) {
    buzzConnected();
  } else {
    buzzNotice();
  }
}

// ============================================================
// LOOP
// ============================================================
void loop() {
  digitalWrite(BUZZER_PIN, LOW);

  unsigned long sekarang = millis();

  // 1. Pastikan koneksi Wi-Fi tetap aktif
  if (WiFi.status() != WL_CONNECTED) {
    waitingResponse = false;
    lcdPrint("\x03 WIFI PUTUS!  ", "Menghubungkan...");
    setupWiFi();
    tampilkanStandby();
    return;
  }

  // 2. Reconnect MQTT non-blocking setiap 3 detik bila terputus
  if (!mqtt.connected()) {
    if (sekarang - lastMqttReconnectAttempt >= MQTT_RECONNECT_INTERVAL) {
      lastMqttReconnectAttempt = sekarang;
      if (connectMqtt() && isLcdStandby) {
        updateStandbyScreen();
      }
    }
  } else {
    mqtt.loop();
  }

  // 3. Proses respons tap yang baru diterima dari callback MQTT
  if (pendingResp.ready) {
    handlePendingTapResponse();
  }

  // 4. Penjaga timeout respons server (5 detik)
  if (waitingResponse && (sekarang - tapStartMs > RESPONSE_TIMEOUT_MS)) {
    waitingResponse = false;
    Serial.println("[MQTT] Timeout menunggu respons server (req_id=" + String(pendingReqId) + ")");
    buzzError();
    lcdPrint("TIMEOUT SERVER! ", "Coba Tap Ulang  ");
    isLcdStandby = false;
    lcdPhase = 1;
    lcdResetTime = millis() + 1800;
  }

  // 5. Kirim heartbeat status online ke EMQX setiap 30 detik
  if (mqtt.connected() && (sekarang - lastHeartbeat >= HEARTBEAT_INTERVAL)) {
    publishDeviceStatus();
  }

  // 6. Update live clock & info sesi di LCD saat standby (setiap 1 detik)
  if (isLcdStandby && (sekarang - lastStandbyTick >= 1000)) {
    lastStandbyTick = sekarang;
    standbySubPhase = (sekarang % 6000 < 3000) ? 0 : 1;
    updateStandbyScreen();
  }

  // 7. Proses State Machine LCD (NON-BLOCKING)
  if (!isLcdStandby && lcdPhase > 0 && (long)(sekarang - lcdResetTime) >= 0) {
    if (lcdPhase == 2) {
      lcdPrint(pendingLcdLine1.c_str(), pendingLcdLine2.c_str());
      lcdPhase = 1;
      lcdResetTime = sekarang + 1100;
    } else if (lcdPhase == 1) {
      tampilkanStandby();
    }
  }

  // 8. Saat menunggu respons server, lewati scan NFC agar mqtt.loop() tetap responsif
  if (waitingResponse) {
    delay(10);
    return;
  }

  String uid = bacaKartu();
  if (uid.length() == 0) {
    delay(10); // Stabilitas stack WiFi/TCP ESP8266
    return;
  }

  // Debounce kartu yang sama
  if (uid == lastUID && (sekarang - lastDebounce) < DEBOUNCE_DELAY) {
    delay(10);
    return;
  }

  lastUID      = uid;
  lastDebounce = sekarang;

  Serial.println("[KARTU] UID Terdeteksi: " + uid);
  prosesTapKartu(uid);
  delay(10);
}
