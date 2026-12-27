#!/usr/bin/env python3
"""
MQTT Subscriber / Connector Service — Sistem B (EMQX Public Broker -> PHP/MySQL)
Penelitian HIMATIF 2026

Peran:
  1. Subscribe persisten ke EMQX Public Broker (broker.emqx.io) pada:
       - {prefix}/tap
       - {prefix}/device/+/status
       - {prefix}/metrics/telemetry
  2. Mencatat timestamp t2 (timestamp_broker_or_service_receive) dalam epoch ms
     seketika pesan tap diterima, menghitung payload_bytes & MQTT packet wire bytes.
  3. Meneruskan transaksi secara terautentikasi ke backend PHP (api/mqtt_ingest.php)
     yang menjamin idempotensi lewat UNIQUE(transaction_id) di MySQL dan mencatat t3.
  4. Mempublikasikan balasan ke ESP32 ({prefix}/response/{device_id}) dan live update
     ke Dashboard Web ({prefix}/live) agar dashboard menampilkan hasil & mencatat t4.
  5. Menyinkronkan perubahan sesi & acara aktif dari MySQL (api/mqtt_sync_state.php)
     ke topik retained EMQX ({prefix}/config/session & {prefix}/config/event) dengan
     interval polling transparan (default 5 detik, kompatibel dengan shared hosting Hostinger).
"""

from __future__ import annotations

import argparse
import json
import logging
import os
import signal
import ssl
import sys
import threading
import time
from pathlib import Path
from typing import Any, Dict, Optional

import paho.mqtt.client as mqtt
import requests

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(message)s",
    datefmt="%Y-%m-%d %H:%M:%S",
)
logger = logging.getLogger("mqtt_subscriber")


def load_dotenv_file(env_path: Path) -> Dict[str, str]:
    """Parser .env sederhana tanpa dependensi eksternal."""
    values: Dict[str, str] = {}
    if not env_path.exists():
        return values
    for raw_line in env_path.read_text(encoding="utf-8", errors="ignore").splitlines():
        line = raw_line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, val = line.split("=", 1)
        key = key.strip()
        val = val.strip().strip('"').strip("'")
        values[key] = val
    return values


def get_cfg(env_map: Dict[str, str], key: str, default: str = "") -> str:
    val = os.environ.get(key)
    if val is not None and val != "":
        return val
    val = env_map.get(key)
    if val is not None and val != "":
        return val
    return default


def parse_bool(val: str, default: bool = False) -> bool:
    if not val:
        return default
    return val.strip().lower() in ("1", "true", "yes", "on")


def now_epoch_ms() -> int:
    return time.time_ns() // 1_000_000


def mqtt_varint_len(remaining_length: int) -> int:
    """Jumlah byte Remaining Length MQTT (1..4 byte)."""
    if remaining_length < 128:
        return 1
    if remaining_length < 16384:
        return 2
    if remaining_length < 2097152:
        return 3
    return 4


def estimate_mqtt_publish_wire_bytes(topic: str, payload_bytes: int, qos: int) -> int:
    """
    Estimasi ukuran paket MQTT PUBLISH di lapisan aplikasi MQTT (tidak termasuk header
    TCP/IP, DNS, TLS handshake, dan keepalive PINGREQ/PINGRESP):
      - Fixed header: 1 byte + varint Remaining Length
      - Variable header: 2 byte panjang topik + UTF-8 topic bytes + (2 byte Packet ID jika QoS > 0)
      - Payload: payload_bytes
      - PUBACK: 4 byte jika QoS == 1
    """
    topic_len = len(topic.encode("utf-8"))
    var_header = 2 + topic_len + (2 if qos > 0 else 0)
    remaining_len = var_header + payload_bytes
    fixed_header = 1 + mqtt_varint_len(remaining_len)
    puback_bytes = 4 if qos == 1 else 0
    return fixed_header + remaining_len + puback_bytes


class MqttPresensiBridge:
    def __init__(self, env_map: Dict[str, str]) -> None:
        self.broker_host = get_cfg(env_map, "MQTT_BROKER_HOST", "broker.emqx.io")
        self.use_tls = parse_bool(get_cfg(env_map, "MQTT_USE_TLS", "false"), False)
        default_port = "8883" if self.use_tls else "1883"
        port_key = "MQTT_TLS_PORT" if self.use_tls else "MQTT_BROKER_PORT"
        self.broker_port = int(get_cfg(env_map, port_key, default_port))

        self.username = get_cfg(env_map, "MQTT_USERNAME", "")
        self.password = get_cfg(env_map, "MQTT_PASSWORD", "")
        self.topic_prefix = get_cfg(env_map, "MQTT_TOPIC_PREFIX", "himatif/presensi/2026").rstrip("/")
        self.qos = max(0, min(1, int(get_cfg(env_map, "MQTT_QOS", "1"))))
        self.keepalive = max(10, int(get_cfg(env_map, "MQTT_KEEPALIVE", "30")))
        self.clean_session = parse_bool(get_cfg(env_map, "MQTT_CLEAN_SESSION", "true"), True)

        self.backend_url = get_cfg(env_map, "MQTT_BACKEND_URL", "http://localhost/Penelitian2026").rstrip("/")
        self.bridge_secret = get_cfg(env_map, "MQTT_BRIDGE_SECRET", "")
        self.device_api_key = get_cfg(env_map, "DEVICE_API_KEY", "")
        self.config_poll_interval = max(0, int(get_cfg(env_map, "MQTT_CONFIG_POLL_INTERVAL", "5")))
        self.system_type = get_cfg(env_map, "MQTT_SYSTEM_TYPE", "mqtt_emqx")

        self.topic_tap = f"{self.topic_prefix}/tap"
        self.topic_live = f"{self.topic_prefix}/live"
        self.topic_telemetry = f"{self.topic_prefix}/metrics/telemetry"
        self.topic_device_status = f"{self.topic_prefix}/device/+/status"
        self.topic_cfg_session = f"{self.topic_prefix}/config/session"
        self.topic_cfg_event = f"{self.topic_prefix}/config/event"

        self._http_local = threading.local()
        self._base_headers: Dict[str, str] = {
            "Content-Type": "application/json",
            "User-Agent": "HIMATIF-MQTT-Bridge/2.0",
        }
        if self.bridge_secret:
            self._base_headers["X-Bridge-Secret"] = self.bridge_secret
        if self.device_api_key:
            self._base_headers["X-API-Key"] = self.device_api_key

        self._stop_event = threading.Event()
        self._config_sync_lock = threading.Lock()
        self._last_config_version: Optional[str] = None
        self._last_sync_error: Optional[str] = None
        self._connected = threading.Event()

        client_id = f"himatif_bridge_{os.getpid()}_{int(time.time()) % 10000}"
        self.client = self._build_mqtt_client(client_id)
        self.client.on_connect = self._on_connect
        self.client.on_disconnect = self._on_disconnect
        self.client.on_message = self._on_message
        self.client.reconnect_delay_set(min_delay=1, max_delay=30)

    def _build_mqtt_client(self, client_id: str) -> mqtt.Client:
        if hasattr(mqtt, "CallbackAPIVersion"):
            client = mqtt.Client(
                callback_api_version=mqtt.CallbackAPIVersion.VERSION2,
                client_id=client_id,
                clean_session=self.clean_session,
                protocol=mqtt.MQTTv311,
            )
        else:
            client = mqtt.Client(
                client_id=client_id,
                clean_session=self.clean_session,
                protocol=mqtt.MQTTv311,
            )

        if self.username:
            client.username_pw_set(self.username, self.password)

        if self.use_tls:
            client.tls_set(tls_version=ssl.PROTOCOL_TLS_CLIENT)

        return client

    def _get_http(self) -> requests.Session:
        """Session HTTP per-thread karena requests.Session tidak thread-safe."""
        sess = getattr(self._http_local, "session", None)
        if sess is None:
            sess = requests.Session()
            sess.headers.update(self._base_headers)
            self._http_local.session = sess
        return sess

    def _on_connect(self, client: mqtt.Client, userdata: Any, flags: Any, reason_code: Any, properties: Any = None) -> None:
        rc = getattr(reason_code, "value", reason_code)
        if rc == 0:
            self._connected.set()
            logger.info(
                "Terhubung ke EMQX Broker %s:%s (TLS=%s, QoS=%s, KeepAlive=%ss, CleanSession=%s)",
                self.broker_host,
                self.broker_port,
                self.use_tls,
                self.qos,
                self.keepalive,
                self.clean_session,
            )
            subs = [
                (self.topic_tap, self.qos),
                (self.topic_telemetry, 0),
                (self.topic_device_status, self.qos),
            ]
            client.subscribe(subs)
            logger.info("Subscribed ke topik: %s", ", ".join(t for t, _ in subs))
            # Paksa sinkronisasi retained config segera setelah connect
            self._last_config_version = None
            threading.Thread(target=self.sync_retained_config_once, daemon=True).start()
        else:
            logger.error("Gagal koneksi ke EMQX Broker, reason_code=%s", reason_code)

    def _on_disconnect(self, client: mqtt.Client, userdata: Any, *args: Any) -> None:
        self._connected.clear()
        logger.warning("Koneksi EMQX terputus (%s). Auto-reconnect aktif...", args)

    def _on_message(self, client: mqtt.Client, userdata: Any, msg: mqtt.MQTTMessage) -> None:
        # Stamp t2 SEGERA pada saat pesan diterima dari broker EMQX
        t2_ms = now_epoch_ms()
        topic = msg.topic
        raw_bytes = msg.payload or b""
        payload_bytes = len(raw_bytes)
        wire_bytes = estimate_mqtt_publish_wire_bytes(topic, payload_bytes, msg.qos)

        try:
            data = json.loads(raw_bytes.decode("utf-8"))
            if not isinstance(data, dict):
                logger.warning("Payload bukan JSON object di topik %s", topic)
                return
        except Exception as exc:
            logger.warning("Gagal decode JSON di topik %s: %s", topic, exc)
            return

        if topic == self.topic_tap:
            threading.Thread(
                target=self._handle_tap,
                args=(data, t2_ms, payload_bytes, wire_bytes, msg.qos),
                daemon=True,
            ).start()
        elif topic == self.topic_telemetry:
            threading.Thread(
                target=self._handle_telemetry,
                args=(data,),
                daemon=True,
            ).start()
        elif topic.startswith(f"{self.topic_prefix}/device/") and topic.endswith("/status"):
            threading.Thread(
                target=self._handle_device_status,
                args=(data,),
                daemon=True,
            ).start()

    def _post_ingest(self, action: str, payload: Dict[str, Any]) -> Optional[Dict[str, Any]]:
        url = f"{self.backend_url}/api/mqtt_ingest.php"
        try:
            resp = self._get_http().post(url, json={"action": action, "payload": payload}, timeout=10)
            if resp.status_code >= 400:
                logger.error("Backend ingest HTTP %s (%s): %s", resp.status_code, action, resp.text[:300])
                return None
            return resp.json()
        except Exception as exc:
            logger.error("Gagal menghubungi %s (%s): %s", url, action, exc)
            return None

    def _handle_tap(
        self,
        data: Dict[str, Any],
        t2_ms: int,
        payload_bytes: int,
        wire_bytes: int,
        qos: int,
    ) -> None:
        device_id = str(data.get("device_id") or "esp32-1")
        tx_id = str(data.get("transaction_id") or "")
        card_uid = str(data.get("card_uid") or data.get("uid") or "").upper()

        ingest_payload = dict(data)
        ingest_payload.update(
            {
                "card_uid": card_uid,
                "device_id": device_id,
                "timestamp_broker_or_service_receive": t2_ms,
                "payload_bytes": payload_bytes,
                "network_bytes": wire_bytes,
                "qos": qos,
                "system_type": data.get("system_type") or self.system_type,
            }
        )

        result = self._post_ingest("tap", ingest_payload)
        if not result:
            # Beri tahu ESP32 jika backend tidak dapat dijangkau
            err_resp = {
                "transaction_id": tx_id,
                "uid": card_uid,
                "status": "error",
                "message": "Server backend tidak merespons",
            }
            self.client.publish(
                f"{self.topic_prefix}/response/{device_id}",
                json.dumps(err_resp, ensure_ascii=False),
                qos=self.qos,
                retain=False,
            )
            return

        # 1. Publish respons ke ESP32 agar LCD & buzzer merespons
        resp_topic = f"{self.topic_prefix}/response/{device_id}"
        esp_response = {
            "transaction_id": result.get("transaction_id", tx_id),
            "uid": result.get("uid", card_uid),
            "status": result.get("status", "error"),
            "name": result.get("name", ""),
            "nim": result.get("nim", ""),
            "telat": result.get("telat", 0),
            "session_id": result.get("session_id", "sesi_1"),
            "session": result.get("session", ""),
            "event_name": result.get("event_name", ""),
            "waktu": result.get("waktu", ""),
            "server_process_ms": result.get("server_process_ms", 0),
            "idempotent_replay": bool(result.get("idempotent_replay", False)),
            "message": result.get("message", ""),
        }
        esp_resp_json = json.dumps(esp_response, ensure_ascii=False, separators=(",", ":"))
        self.client.publish(resp_topic, esp_resp_json, qos=self.qos, retain=False)

        # 2. Publish ke topik live untuk Web Dashboard (mencatat t4 saat tampil)
        live_event = {
            "type": "tap",
            "transaction_id": result.get("transaction_id", tx_id),
            "test_id": result.get("test_id", ""),
            "device_id": device_id,
            "uid": result.get("uid", card_uid),
            "card_uid": result.get("card_uid", card_uid),
            "name": result.get("name", ""),
            "nim": result.get("nim", ""),
            "status": result.get("status", "error"),
            "telat": result.get("telat", 0),
            "session_id": result.get("session_id", "sesi_1"),
            "session": result.get("session", ""),
            "event_name": result.get("event_name", ""),
            "waktu": result.get("waktu", ""),
            "message": result.get("message", ""),
            "idempotent_replay": bool(result.get("idempotent_replay", False)),
            "duplicate_flag": result.get("duplicate_flag", 0),
            "database_record_count": result.get("database_record_count", 0),
            "timestamp_tap": result.get("timestamp_tap"),
            "timestamp_publish_or_request": result.get("timestamp_publish_or_request"),
            "timestamp_broker_or_service_receive": result.get("timestamp_broker_or_service_receive", t2_ms),
            "timestamp_database_commit": result.get("timestamp_database_commit"),
        }
        live_json = json.dumps(live_event, ensure_ascii=False, separators=(",", ":"))
        self.client.publish(self.topic_live, live_json, qos=self.qos, retain=False)

        t0 = result.get("timestamp_tap")
        t3 = result.get("timestamp_database_commit")
        db_lat = f"{t3 - t0}ms" if (isinstance(t0, int) and isinstance(t3, int)) else "n/a"
        logger.info(
            "[TAP] tx=%s uid=%s status=%s dup=%s db_cnt=%s payload=%dB wire=%dB t3-t0=%s",
            result.get("transaction_id", tx_id),
            card_uid,
            result.get("status"),
            result.get("duplicate_flag", 0),
            result.get("database_record_count", 0),
            payload_bytes,
            wire_bytes,
            db_lat,
        )

    def _handle_telemetry(self, data: Dict[str, Any]) -> None:
        res = self._post_ingest("telemetry", data)
        if res and res.get("success"):
            logger.info(
                "[TELEMETRY] tx=%s rtt=%sms heap=%sB rssi=%sdBm",
                data.get("transaction_id"),
                data.get("esp_rtt_ms"),
                data.get("esp_free_heap"),
                data.get("esp_rssi"),
            )

    def _handle_device_status(self, data: Dict[str, Any]) -> None:
        self._post_ingest("device_status", data)
        logger.info(
            "[DEVICE] id=%s status=%s lwt=%s",
            data.get("device_id", "esp32-1"),
            data.get("status", "unknown"),
            data.get("lwt", False),
        )

    def sync_retained_config_once(self) -> None:
        """
        Sinkronkan sesi & acara aktif dari MySQL ke topik retained EMQX.
        Interval polling didokumentasikan secara transparan (MQTT_CONFIG_POLL_INTERVAL).
        """
        if not self._connected.is_set():
            return
        if not self._config_sync_lock.acquire(blocking=False):
            return
        url = f"{self.backend_url}/api/mqtt_sync_state.php"
        try:
            resp = self._get_http().get(url, timeout=8)
            if resp.status_code != 200:
                err_key = f"http_{resp.status_code}"
                if self._last_sync_error != err_key:
                    self._last_sync_error = err_key
                    logger.warning("Config sync HTTP %s dari %s: %s", resp.status_code, url, resp.text[:200])
                return
            data = resp.json()
            if not data.get("success"):
                return
            self._last_sync_error = None
            ver = str(data.get("config_version", "0"))
            if ver == self._last_config_version:
                return
            self._last_config_version = ver

            sess = data.get("active_session")
            if isinstance(sess, dict):
                self.client.publish(
                    self.topic_cfg_session,
                    json.dumps(sess, ensure_ascii=False, separators=(",", ":")),
                    qos=self.qos,
                    retain=True,
                )

            ev = data.get("active_event") or {"id": 0, "name": "Presensi Umum"}
            self.client.publish(
                self.topic_cfg_event,
                json.dumps(ev, ensure_ascii=False, separators=(",", ":")),
                qos=self.qos,
                retain=True,
            )
            logger.info(
                "[CONFIG SYNC] Retained config dipublikasikan (ver=%s, sesi=%s, acara=%s)",
                ver,
                sess.get("id") if isinstance(sess, dict) else "-",
                ev.get("name") if isinstance(ev, dict) else "-",
            )
        except Exception as exc:
            err_msg = str(exc)
            if self._last_sync_error != err_msg:
                self._last_sync_error = err_msg
                logger.warning("Config sync gagal menghubungi %s: %s", url, exc)
        finally:
            self._config_sync_lock.release()

    def _config_poller_loop(self) -> None:
        if self.config_poll_interval <= 0:
            return
        logger.info("Config sync poller aktif setiap %d detik (kompatibel Hostinger shared hosting).", self.config_poll_interval)
        while not self._stop_event.wait(self.config_poll_interval):
            self.sync_retained_config_once()

    def run_forever(self) -> None:
        logger.info("Memulai HIMATIF MQTT Subscriber Bridge -> %s", self.backend_url)
        self.client.connect(self.broker_host, self.broker_port, keepalive=self.keepalive)

        poller = threading.Thread(target=self._config_poller_loop, daemon=True)
        poller.start()

        self.client.loop_start()
        try:
            while not self._stop_event.is_set():
                time.sleep(0.5)
        finally:
            self.client.loop_stop()
            self.client.disconnect()
            logger.info("MQTT Subscriber Bridge berhenti dengan bersih.")

    def stop(self) -> None:
        self._stop_event.set()

    def simulate_tap(self, uid: str, device_id: str = "esp32-sim", duplicate: bool = False) -> None:
        """
        Utilitas uji cepat publish 1 transaksi tap (dan opsional duplikasi QoS 1).
        Menggunakan klien publisher terpisah agar TIDAK ikut subscribe topik tap
        dan tidak menyebabkan duplikasi palsu saat daemon subscriber sedang berjalan.
        """
        sim_connected = threading.Event()
        resp_topic = f"{self.topic_prefix}/response/{device_id}"
        sim_client = self._build_mqtt_client(f"himatif_sim_{os.getpid()}_{int(time.time()) % 10000}")

        def _sim_on_connect(client: mqtt.Client, userdata: Any, flags: Any, reason_code: Any, properties: Any = None) -> None:
            rc = getattr(reason_code, "value", reason_code)
            if rc == 0:
                sim_connected.set()
                client.subscribe(resp_topic, qos=self.qos)

        def _sim_on_message(client: mqtt.Client, userdata: Any, msg: mqtt.MQTTMessage) -> None:
            try:
                logger.info("[SIM RESPONSE] %s -> %s", msg.topic, msg.payload.decode("utf-8", errors="ignore"))
            except Exception:
                pass

        sim_client.on_connect = _sim_on_connect
        sim_client.on_message = _sim_on_message
        sim_client.connect(self.broker_host, self.broker_port, keepalive=self.keepalive)
        sim_client.loop_start()
        if not sim_connected.wait(timeout=10):
            logger.error("Timeout koneksi ke EMQX Public Broker untuk simulasi.")
            sim_client.loop_stop()
            return

        t0 = now_epoch_ms()
        tx_id = f"TX-{device_id}-{t0}-SIM1"
        t1 = now_epoch_ms()
        payload = {
            "transaction_id": tx_id,
            "card_uid": uid.upper(),
            "device_id": device_id,
            "timestamp_tap": t0,
            "timestamp_publish_or_request": t1,
            "qos": self.qos,
            "free_heap": 215000,
            "rssi": -55,
        }
        raw = json.dumps(payload, separators=(",", ":"))
        info = sim_client.publish(self.topic_tap, raw, qos=self.qos, retain=False)
        info.wait_for_publish(timeout=5)
        logger.info("Simulasi tap terkirim: tx=%s uid=%s (%d bytes)", tx_id, uid.upper(), len(raw.encode("utf-8")))

        if duplicate:
            time.sleep(0.5)
            info2 = sim_client.publish(self.topic_tap, raw, qos=self.qos, retain=False)
            info2.wait_for_publish(timeout=5)
            logger.info("Simulasi retransmission QoS 1 terkirim dengan tx_id identik: %s", tx_id)

        time.sleep(2.0)
        sim_client.loop_stop()
        sim_client.disconnect()


def main() -> None:
    parser = argparse.ArgumentParser(description="HIMATIF EMQX Public Broker MQTT Subscriber Connector")
    parser.add_argument("--env", default=str(Path(__file__).resolve().parent.parent / ".env"), help="Path ke file .env")
    parser.add_argument("--simulate-tap", metavar="UID", help="Kirim 1 pesan tap simulasi (UID dummy) ke broker lalu keluar")
    parser.add_argument("--simulate-duplicate", action="store_true", help="Kirim ulang transaction_id yang sama untuk uji idempotensi QoS 1")
    args = parser.parse_args()

    env_map = load_dotenv_file(Path(args.env))
    bridge = MqttPresensiBridge(env_map)

    if args.simulate_tap:
        bridge.simulate_tap(args.simulate_tap, duplicate=args.simulate_duplicate)
        return

    def _sig_handler(signum: int, frame: Any) -> None:
        logger.info("Sinyal berhenti diterima (%s), menutup koneksi...", signum)
        bridge.stop()

    signal.signal(signal.SIGINT, _sig_handler)
    signal.signal(signal.SIGTERM, _sig_handler)
    bridge.run_forever()


if __name__ == "__main__":
    main()
