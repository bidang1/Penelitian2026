<?php
// EMQX Cloud REST API v5 publish helper and active session state persistence

if (!defined('EMQX_API_URL')) {
    require_once __DIR__ . '/../config.php';
}

/**
 * Build the EMQX REST API v5 /publish request payload and metadata.
 */
function emqxBuildPublishRequest(string $topic, array|string $payload, int $qos = 1, bool $retain = false): array
{
    $apiUrl = defined('EMQX_API_URL') ? EMQX_API_URL : '';
    $url = rtrim($apiUrl, '/') . '/publish';

    if (is_array($payload)) {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $payloadStr = ($encoded !== false) ? $encoded : '{}';
    } else {
        $payloadStr = $payload;
    }

    $payloadBytes = strlen($payloadStr);
    $clampedQos = max(0, min(2, $qos));

    $bodyJson = json_encode([
        'topic'   => $topic,
        'payload' => $payloadStr,
        'qos'     => $clampedQos,
        'retain'  => $retain,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return [
        'url'           => $url,
        'body'          => ($bodyJson !== false) ? $bodyJson : '{}',
        'payload_bytes' => $payloadBytes,
    ];
}

/**
 * Publish a message to EMQX via REST API v5 (or an injected transport for tests).
 * Never throws on network, credential, or broker errors.
 */
function emqxPublish(string $topic, array|string $payload, int $qos = 1, bool $retain = false, ?callable $transport = null): array
{
    $start = microtime(true);
    $req = emqxBuildPublishRequest($topic, $payload, $qos, $retain);
    $payloadBytes = $req['payload_bytes'];

    try {
        if ($transport === null) {
            $apiKey = defined('EMQX_API_KEY') ? (string)EMQX_API_KEY : '';
            $apiSecret = defined('EMQX_API_SECRET') ? (string)EMQX_API_SECRET : '';

            if ($apiKey === '' || $apiSecret === '') {
                return [
                    'ok'            => false,
                    'http_code'     => 0,
                    'publish_ms'    => round((microtime(true) - $start) * 1000, 2),
                    'payload_bytes' => $payloadBytes,
                    'error'         => 'EMQX API credentials not configured',
                ];
            }

            if (!function_exists('curl_init')) {
                return [
                    'ok'            => false,
                    'http_code'     => 0,
                    'publish_ms'    => round((microtime(true) - $start) * 1000, 2),
                    'payload_bytes' => $payloadBytes,
                    'error'         => 'cURL extension is not available',
                ];
            }

            $ch = curl_init($req['url']);
            if ($ch === false) {
                return [
                    'ok'            => false,
                    'http_code'     => 0,
                    'publish_ms'    => round((microtime(true) - $start) * 1000, 2),
                    'payload_bytes' => $payloadBytes,
                    'error'         => 'Failed to initialize cURL',
                ];
            }

            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $req['body'],
                CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
                CURLOPT_USERPWD        => $apiKey . ':' . $apiSecret,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                CURLOPT_TIMEOUT        => 3,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_RETURNTRANSFER => true,
            ]);

            $respBody = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = ($respBody === false) ? curl_error($ch) : null;
            curl_close($ch);

            $result = [
                'http_code' => $httpCode,
                'body'      => is_string($respBody) ? $respBody : '',
                'error'     => ($curlErr !== null && $curlErr !== '') ? $curlErr : null,
            ];
        } else {
            $raw = $transport($req['url'], $req['body']);
            $result = [
                'http_code' => (int)($raw['http_code'] ?? 0),
                'body'      => (string)($raw['body'] ?? ''),
                'error'     => isset($raw['error']) && $raw['error'] !== '' ? (string)$raw['error'] : null,
            ];
        }

        $httpCode = $result['http_code'];
        $error = $result['error'];

        // EMQX v5 returns 200 OK when matched, and 202 Accepted when no_matching_subscribers
        $ok = ($error === null) && ($httpCode === 200 || $httpCode === 202);
        if (!$ok && $error === null) {
            $error = $httpCode > 0
                ? "EMQX API returned HTTP {$httpCode}"
                : 'Unknown EMQX publish error';
        }

        return [
            'ok'            => $ok,
            'http_code'     => $httpCode,
            'publish_ms'    => round((microtime(true) - $start) * 1000, 2),
            'payload_bytes' => $payloadBytes,
            'error'         => $ok ? null : $error,
        ];
    } catch (\Throwable $e) {
        return [
            'ok'            => false,
            'http_code'     => 0,
            'publish_ms'    => round((microtime(true) - $start) * 1000, 2),
            'payload_bytes' => $payloadBytes,
            'error'         => $e->getMessage(),
        ];
    }
}

/**
 * Retrieve the currently active attendance session state from app_settings.
 */
function getActiveSessionState(PDO $db): array
{
    $default = [
        'id'     => 'sesi_1',
        'name'   => 'Sesi 1 (Datang / Pagi)',
        'status' => 'aktif',
    ];

    try {
        $stmt = $db->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute(['active_session']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || !isset($row['setting_value'])) {
            return $default;
        }

        $decoded = json_decode((string)$row['setting_value'], true);
        if (!is_array($decoded)) {
            return $default;
        }

        $id = trim((string)($decoded['id'] ?? ''));
        $name = trim((string)($decoded['name'] ?? ''));
        $status = (strtolower(trim((string)($decoded['status'] ?? ''))) === 'nonaktif')
            ? 'nonaktif'
            : 'aktif';

        return [
            'id'     => $id !== '' ? $id : $default['id'],
            'name'   => $name !== '' ? $name : $default['name'],
            'status' => $status,
        ];
    } catch (\Throwable $e) {
        return $default;
    }
}

/**
 * Persist the active attendance session state into app_settings across MySQL and SQLite.
 */
function saveActiveSessionState(PDO $db, string $id, string $name, string $status): array
{
    $normalizedId = trim($id);
    if ($normalizedId === '') {
        $normalizedId = 'sesi_1';
    }

    $normalizedName = trim($name);
    if ($normalizedName === '') {
        $normalizedName = 'Sesi 1 (Datang / Pagi)';
    }

    $normalizedStatus = (strtolower(trim($status)) === 'nonaktif') ? 'nonaktif' : 'aktif';

    $state = [
        'id'     => $normalizedId,
        'name'   => $normalizedName,
        'status' => $normalizedStatus,
    ];

    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        $json = '{}';
    }

    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $sql = '
            INSERT INTO app_settings (setting_key, setting_value, updated_at)
            VALUES (?, ?, CURRENT_TIMESTAMP)
            ON CONFLICT(setting_key) DO UPDATE SET
                setting_value = excluded.setting_value,
                updated_at = CURRENT_TIMESTAMP
        ';
    } else {
        $sql = '
            INSERT INTO `app_settings` (`setting_key`, `setting_value`)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE
                `setting_value` = VALUES(`setting_value`),
                `updated_at` = CURRENT_TIMESTAMP
        ';
    }

    $stmt = $db->prepare($sql);
    $stmt->execute(['active_session', $json]);

    return $state;
}
