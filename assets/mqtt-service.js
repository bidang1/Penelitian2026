// mqtt-service.js: Browser MQTT-over-WSS client for EMQX Cloud realtime sync

(function () {
  window.isMqttConnected = false;

  let mqttClient = null;
  let refreshTimer = null;
  let eventRefreshTimer = null;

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
      if (typeof window.loadRekap === 'function') window.loadRekap();
      if (typeof window.loadMqttMetrics === 'function') window.loadMqttMetrics();
    }, 250);
  }

  function triggerDebouncedEventsRefresh() {
    if (eventRefreshTimer) clearTimeout(eventRefreshTimer);
    eventRefreshTimer = setTimeout(() => {
      if (typeof window.loadEvents === 'function') window.loadEvents();
    }, 250);
  }

  function handleDeviceStatus(data) {
    if (data && data.status === 'online') {
      setEspStatus('ONLINE (EMQX)', true);
    } else {
      setEspStatus('OFFLINE (LWT)', false);
    }
  }

  function isLateValue(v) {
    return v === true || v === 1 || v === '1' || v === 'true';
  }

  function handleLiveMessage(data) {
    if (!data || typeof data !== 'object') return;

    if (data.type === 'refresh') {
      triggerDebouncedRefresh();
      return;
    }

    if (data.type !== 'tap') return;

    const uid = data.uid || '-';
    const displayName = data.name || uid;
    const isLate = isLateValue(data.telat);

    if (data.status === 'unknown') {
      if (typeof window.loadUnknownCards === 'function') window.loadUnknownCards();
      if (typeof window.showToast === 'function') {
        window.showToast(`Kartu Baru Terdeteksi: ${uid}`, 'warning');
      }
      if (typeof window.playTapChime === 'function') window.playTapChime();
    } else if (data.status === 'not_allowed') {
      if (typeof window.showToast === 'function') {
        window.showToast(
          `Presensi Ditolak: ${displayName} (${data.message || 'Akses Ditolak'})`,
          'danger'
        );
      }
    } else if (data.status === 'already_attended') {
      if (typeof window.showToast === 'function') {
        const sessLabel = data.session ? ` [${data.session}]` : '';
        window.showToast(`Sudah Absen: ${displayName}${sessLabel}`, 'info');
      }
    } else if (data.status === 'registered') {
      if (typeof window.updateLiveFeed === 'function') {
        window.updateLiveFeed(displayName, data.waktu || '', true, isLate);
      }
      if (typeof window.showToast === 'function') {
        const sessLabel = data.session ? ` [${data.session}]` : '';
        const timeLabel = data.waktu ? ` (${data.waktu})` : '';
        if (isLate) {
          window.showToast(`Presensi (TELAT): ${displayName}${sessLabel}${timeLabel}`, 'warning');
        } else {
          window.showToast(`Presensi: ${displayName}${sessLabel}${timeLabel}`, 'success');
        }
      }
    }

    triggerDebouncedRefresh();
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
      if (!res.ok) {
        throw new Error(`HTTP ${res.status}`);
      }
      cfg = await res.json();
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

    if (typeof window.mqtt === 'undefined' || typeof window.mqtt.connect !== 'function') {
      console.warn('[MQTT] Pustaka mqtt.js tidak tersedia.');
      setEspStatus('MQTT OFFLINE', false);
      setConnBadge('TERPUTUS (POLLING)', 'badge-warning');
      return;
    }

    const prefix = String(cfg.topic_prefix || 'himatif/presensi').replace(/\/+$/, '');
    const brokerUrl = `wss://${cfg.host}:${cfg.ws_port}/mqtt`;
    const clientId = 'web_himatif_' + Math.random().toString(16).slice(2, 10);

    mqttClient = window.mqtt.connect(brokerUrl, {
      username: cfg.username,
      password: cfg.password,
      clientId,
      clean: true,
      reconnectPeriod: 3000,
      connectTimeout: 8000,
      keepalive: 30,
    });

    mqttClient.on('connect', () => {
      window.isMqttConnected = true;
      setConnBadge('TERHUBUNG (WSS)', 'badge-success');

      const topics = [
        `${prefix}/live`,
        `${prefix}/device/+/status`,
        `${prefix}/config/#`,
      ];
      mqttClient.subscribe(topics, { qos: 1 }, (err) => {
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

      if (topic.startsWith(`${prefix}/device/`) && topic.endsWith('/status')) {
        handleDeviceStatus(data);
        return;
      }

      if (topic === `${prefix}/config/session`) {
        if (typeof window.updateActiveSessionDisplay === 'function') {
          window.updateActiveSessionDisplay(data);
        }
        return;
      }

      if (topic === `${prefix}/config/event`) {
        if (typeof window.updateActiveEventDisplay === 'function') {
          window.updateActiveEventDisplay(data && Number(data.id) > 0 ? data : null);
        }
        triggerDebouncedEventsRefresh();
        return;
      }

      if (topic === `${prefix}/live`) {
        handleLiveMessage(data);
      }
    });
  }

  window.initMqttClient = initMqttClient;

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initMqttClient);
  } else {
    initMqttClient();
  }
})();
