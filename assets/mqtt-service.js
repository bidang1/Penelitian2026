// ============================================================
// mqtt-service.js — Browser MQTT-over-WSS Client (EMQX Public Broker)
// Sistem B (Penelitian HIMATIF 2026)
//   - Subscribe: {prefix}/live, {prefix}/device/+/status, {prefix}/config/#
//   - Mengukur t4 (timestamp_dashboard_visible) via requestAnimationFrame
//     setelah transaksi tampil di UI, lalu melaporkan ke api/mqtt_metrics.php
//   - Sinkronisasi retained config sesi & acara ke EMQX Public Broker
// ============================================================

(function () {
  window.isMqttConnected = false;
  window.mqttConfig = null;

  let mqttClient = null;
  let topicPrefix = 'himatif/presensi/2026';
  let defaultQos = 1;
  let refreshTimer = null;
  let eventRefreshTimer = null;
  const recordedT4TxIds = new Set();

  function setConnBadge(text, badgeClass) {
    const badge = document.getElementById('mqtt-conn-badge');
    if (!badge) return;
    badge.textContent = text;
    badge.className = `badge ${badgeClass} font-mono text-xs`;
  }

  function setEspStatus(text, isOnline) {
    const espText = document.getElementById('esp-status-text');
    const espDot = document.getElementById('esp-dot');
    if (espText) espText.textContent = text;
    if (espDot) espDot.className = isOnline ? 'esp-dot online' : 'esp-dot offline';
  }

  function triggerDebouncedRefresh() {
    if (refreshTimer) clearTimeout(refreshTimer);
    refreshTimer = setTimeout(() => {
      if (typeof window.loadDashboard === 'function') window.loadDashboard();
      if (window.state && window.state.currentPanel === 'rekap' && typeof window.loadRekap === 'function') {
        window.loadRekap();
      }
      if (typeof window.loadMqttMetrics === 'function') window.loadMqttMetrics();
    }, 200);
  }

  function triggerDebouncedEventsRefresh() {
    if (eventRefreshTimer) clearTimeout(eventRefreshTimer);
    eventRefreshTimer = setTimeout(() => {
      if (typeof window.loadEvents === 'function') window.loadEvents();
    }, 250);
  }

  function isLateValue(v) {
    return v === true || v === 1 || v === '1' || v === 'true';
  }

  /**
   * Catat timestamp t4 (timestamp_dashboard_visible) tepat setelah transaksi
   * dirender pada frame browser, lalu kirim ke backend untuk kalkulasi T_E2E = t4 - t0.
   */
  function reportDashboardVisible(transactionId) {
    if (!transactionId || recordedT4TxIds.has(transactionId)) return;
    recordedT4TxIds.add(transactionId);

    // Pastikan browser benar-benar menyelesaikan paint DOM sebelum mencap t4
    const captureAndSend = () => {
      const t4 = Date.now();
      fetch('api/mqtt_metrics.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({
          action: 'record_dashboard_visible',
          transaction_id: transactionId,
          timestamp_dashboard_visible: t4,
        }),
      })
        .then(() => {
          if (typeof window.loadMqttMetrics === 'function') {
            setTimeout(() => window.loadMqttMetrics(), 250);
          }
        })
        .catch((err) => {
          console.warn('[MQTT] Gagal melaporkan t4 dashboard visible:', err);
        });
    };

    if (typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(() => window.requestAnimationFrame(captureAndSend));
    } else {
      setTimeout(captureAndSend, 16);
    }
  }

  function handleDeviceStatus(data) {
    if (!data || typeof data !== 'object') return;
    if (data.status === 'online') {
      const devLabel = data.device_id ? `ONLINE (${data.device_id})` : 'ONLINE (EMQX)';
      setEspStatus(devLabel, true);
    } else {
      const reason = data.lwt ? 'OFFLINE (LWT)' : 'OFFLINE';
      setEspStatus(reason, false);
    }
  }

  function handleLiveMessage(data) {
    if (!data || typeof data !== 'object') return;

    if (data.type === 'refresh') {
      triggerDebouncedRefresh();
      return;
    }

    if (data.type !== 'tap') return;

    const uid = data.uid || data.card_uid || '-';
    const displayName = data.name || uid;
    const isLate = isLateValue(data.telat);
    const txId = data.transaction_id || '';
    const isReplay = data.idempotent_replay === true;

    if (data.status === 'unknown') {
      if (typeof window.loadUnknownCards === 'function') window.loadUnknownCards();
      if (typeof window.showToast === 'function') {
        window.showToast(`Kartu Baru Terdeteksi: ${uid}`, 'warning');
      }
      if (typeof window.playTapChime === 'function') window.playTapChime();
    } else if (data.status === 'not_allowed') {
      if (typeof window.showToast === 'function') {
        window.showToast(`Presensi Ditolak: ${displayName} (${data.message || 'Akses Ditolak'})`, 'danger');
      }
    } else if (data.status === 'already_attended') {
      if (typeof window.showToast === 'function') {
        const sessLabel = data.session ? ` [${data.session}]` : '';
        window.showToast(`Sudah Absen: ${displayName}${sessLabel}`, 'info');
      }
    } else if (data.status === 'registered') {
      if (typeof window.updateLiveFeed === 'function') {
        window.updateLiveFeed(displayName, data.waktu || '', !isReplay, isLate);
      }
      if (typeof window.showToast === 'function') {
        const sessLabel = data.session ? ` [${data.session}]` : '';
        const timeLabel = data.waktu ? ` (${data.waktu})` : '';
        if (isReplay) {
          window.showToast(`QoS 1 Replay (Idempoten): ${displayName}${sessLabel}`, 'info');
        } else if (isLate) {
          window.showToast(`Presensi (TELAT): ${displayName}${sessLabel}${timeLabel}`, 'warning');
        } else {
          window.showToast(`Presensi: ${displayName}${sessLabel}${timeLabel}`, 'success');
        }
      }
    }

    // Laporkan t4 setelah transaksi ditampilkan di UI (hanya pada transaksi pertama, bukan replay)
    if (txId && !isReplay) {
      reportDashboardVisible(txId);
    }

    triggerDebouncedRefresh();
  }

  /**
   * Publish konfigurasi retained (config/session atau config/event) ke EMQX Public Broker
   * segera setelah disimpan di MySQL.
   */
  function publishMqttRetainedConfig(subtopic, payloadObj) {
    if (!mqttClient || !window.isMqttConnected) return false;
    try {
      const cleanSub = String(subtopic || '').replace(/^\/+/, '');
      const fullTopic = `${topicPrefix}/${cleanSub}`;
      const body = JSON.stringify(payloadObj || {});
      mqttClient.publish(fullTopic, body, { qos: defaultQos, retain: true });
      return true;
    } catch (err) {
      console.warn('[MQTT] Gagal publish retained config:', err);
      return false;
    }
  }

  /**
   * Toggle status telat langsung ke MySQL API (pengganti fungsi lama di firebase-service.js).
   */
  async function toggleLogLateStatus(logId) {
    if (!logId) return false;
    try {
      const res = await fetch('api/attendance.php', {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: Number(logId), action: 'toggle_late' }),
      });
      const data = await res.json();
      if (data && data.success) {
        const isLate = Number(data.telat) === 1;
        if (typeof window.showToast === 'function') {
          window.showToast(
            `Status ${data.name || 'Mahasiswa'} diubah ke: ${isLate ? 'TELAT' : 'TEPAT WAKTU'}`,
            isLate ? 'warning' : 'success'
          );
        }
        if (typeof window.loadDashboard === 'function') window.loadDashboard();
        if (typeof window.loadRekap === 'function') window.loadRekap();
        return true;
      }
      if (typeof window.showToast === 'function') {
        window.showToast((data && data.message) || 'Gagal mengubah status telat', 'danger');
      }
    } catch (e) {
      console.error('[MQTT/MySQL] Toggle late status error:', e);
      if (typeof window.showToast === 'function') {
        window.showToast('Gagal mengubah status kehadiran', 'danger');
      }
    }
    return false;
  }

  async function initMqttClient() {
    if (mqttClient) {
      try {
        mqttClient.end(true);
      } catch (_) {}
      mqttClient = null;
    }

    window.isMqttConnected = false;
    setConnBadge('MENGHUBUNGKAN...', 'badge-secondary');

    let cfg = null;
    try {
      const res = await fetch('api/mqtt_config.php', {
        credentials: 'same-origin',
        cache: 'no-store',
      });
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      cfg = await res.json();
      window.mqttConfig = cfg;
    } catch (err) {
      console.warn('[MQTT] Gagal memuat konfigurasi broker:', err);
      setEspStatus('MQTT OFFLINE', false);
      setConnBadge('TERPUTUS (POLLING)', 'badge-warning');
      return;
    }

    if (!cfg || !cfg.enabled) {
      setEspStatus('BELUM KONFIG', false);
      setConnBadge('BELUM KONFIG', 'badge-secondary');
      return;
    }

    // Sinkronkan tampilan sesi & test_id awal dari MySQL
    if (cfg.active_session && typeof window.updateActiveSessionDisplay === 'function') {
      window.updateActiveSessionDisplay(cfg.active_session);
    }
    const testIdInput = document.getElementById('mqtt-active-test-id');
    if (testIdInput && cfg.active_test_id) {
      testIdInput.value = cfg.active_test_id;
    }
    const brokerInfoEl = document.getElementById('mqtt-broker-info');
    if (brokerInfoEl) {
      const proto = cfg.use_wss ? 'WSS' : 'WS';
      const port = cfg.use_wss ? cfg.wss_port : cfg.ws_port;
      brokerInfoEl.textContent = `${cfg.host}:${port} (${proto}) • Prefix: ${cfg.topic_prefix} • QoS ${cfg.qos}`;
    }

    if (typeof window.mqtt === 'undefined' || typeof window.mqtt.connect !== 'function') {
      console.warn('[MQTT] Pustaka mqtt.js tidak tersedia.');
      setEspStatus('MQTT OFFLINE', false);
      setConnBadge('TERPUTUS (POLLING)', 'badge-warning');
      return;
    }

    topicPrefix = String(cfg.topic_prefix || 'himatif/presensi/2026').replace(/\/+$/, '');
    defaultQos = Number(cfg.qos) === 0 ? 0 : 1;

    // Jika halaman dibuka lewat HTTPS, wajib pakai WSS agar tidak diblokir mixed content
    const forceWss = window.location.protocol === 'https:';
    const useWss = forceWss || cfg.use_wss !== false;
    const protocol = useWss ? 'wss' : 'ws';
    const wsPort = useWss ? (cfg.wss_port || 8084) : (cfg.ws_port || 8083);
    const brokerUrl = `${protocol}://${cfg.host}:${wsPort}/mqtt`;
    const clientId = 'web_himatif_' + Math.random().toString(16).slice(2, 10);

    const connectOpts = {
      clientId,
      clean: cfg.clean_session !== false,
      reconnectPeriod: 3000,
      connectTimeout: 8000,
      keepalive: Number(cfg.keepalive) || 30,
    };
    if (cfg.username) {
      connectOpts.username = cfg.username;
      connectOpts.password = cfg.password || '';
    }

    mqttClient = window.mqtt.connect(brokerUrl, connectOpts);

    mqttClient.on('connect', () => {
      window.isMqttConnected = true;
      setConnBadge(`TERHUBUNG (${protocol.toUpperCase()})`, 'badge-success');

      const topics = [
        `${topicPrefix}/live`,
        `${topicPrefix}/device/+/status`,
        `${topicPrefix}/config/#`,
      ];
      mqttClient.subscribe(topics, { qos: defaultQos }, (err) => {
        if (err) {
          console.warn('[MQTT] Gagal subscribe topik:', err);
        }
      });
    });

    const handleDisconnect = () => {
      window.isMqttConnected = false;
      setConnBadge('TERPUTUS (POLLING)', 'badge-warning');
    };

    mqttClient.on('close', handleDisconnect);
    mqttClient.on('offline', handleDisconnect);
    mqttClient.on('error', (err) => {
      console.warn('[MQTT] Koneksi error:', err && err.message ? err.message : err);
      handleDisconnect();
    });

    mqttClient.on('message', (topic, messageBuf) => {
      let data = null;
      try {
        const raw = typeof messageBuf === 'string' ? messageBuf : messageBuf.toString();
        data = JSON.parse(raw);
      } catch (_) {
        return;
      }
      if (!data || typeof data !== 'object') return;

      if (topic.startsWith(`${topicPrefix}/device/`) && topic.endsWith('/status')) {
        handleDeviceStatus(data);
        return;
      }

      if (topic === `${topicPrefix}/config/session`) {
        if (typeof window.updateActiveSessionDisplay === 'function') {
          window.updateActiveSessionDisplay(data);
        }
        return;
      }

      if (topic === `${topicPrefix}/config/event`) {
        if (typeof window.updateActiveEventDisplay === 'function') {
          window.updateActiveEventDisplay(data && Number(data.id) > 0 ? data : null);
        }
        triggerDebouncedEventsRefresh();
        return;
      }

      if (topic === `${topicPrefix}/live`) {
        handleLiveMessage(data);
      }
    });
  }

  window.initMqttClient = initMqttClient;
  window.publishMqttRetainedConfig = publishMqttRetainedConfig;
  window.toggleLogLateStatus = toggleLogLateStatus;

  if (document.readyState === 'complete') {
    initMqttClient();
  } else {
    document.addEventListener('DOMContentLoaded', initMqttClient);
  }
})();
