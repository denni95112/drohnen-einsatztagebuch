<?php
namespace App\Services;

use App\Utils\HttpTransport;

/**
 * Read-only client for the optional UAV-BOS Customer API.
 */
class UavBosApiService {
    private const PLACEHOLDER_TOKEN = 'TOKEN';
    private const PLACEHOLDER_URL = 'URL';

    /**
     * UAV-BOS features are opt-in, even if credentials are configured.
     */
    public static function isEnabled(): bool {
        $config = self::getConfig();
        return !empty($config['enabled'])
            && !empty($config['api_token'])
            && !empty($config['api_url'])
            && $config['api_token'] !== self::PLACEHOLDER_TOKEN
            && $config['api_url'] !== self::PLACEHOLDER_URL;
    }

    /**
     * @return array<string, mixed>
     */
    private static function getConfig(): array {
        static $config = null;
        if ($config !== null) {
            return $config;
        }

        $configPath = dirname(__DIR__, 2) . '/config/config.php';
        if (!is_file($configPath)) {
            return $config = [];
        }

        $appConfig = include $configPath;
        $uavBos = is_array($appConfig) ? ($appConfig['uav_bos'] ?? []) : [];
        $config = is_array($uavBos) ? [
            'enabled' => ($uavBos['enabled'] ?? false) === true,
            'api_token' => trim((string) ($uavBos['api_token'] ?? '')),
            'api_url' => self::normalizeBaseUrl((string) ($uavBos['api_url'] ?? '')),
        ] : [];
        return $config;
    }

    /**
     * Accept a pasted API URL with or without the API's /v1 suffix.
     */
    public static function normalizeBaseUrl(string $url): string {
        $url = rtrim(trim($url), '/');
        return preg_replace('#/v1$#i', '', $url) ?? $url;
    }

    /**
     * Test credentials without requiring that the integration is enabled.
     *
     * @return array{success: bool, message?: string, error?: string}
     */
    public static function testConnection(string $url, string $token): array {
        $url = self::normalizeBaseUrl($url);
        $token = trim($token);
        if ($url === '') {
            return ['success' => false, 'error' => 'Trage zuerst die Adresse ein.'];
        }
        if ($token === '') {
            return ['success' => false, 'error' => 'Trage zuerst den API-Key ein.'];
        }

        $requestUrl = $url . '/v1/missions?limit=1';
        $result = HttpTransport::request($requestUrl, 'GET', [
            'X-API-Key: ' . $token,
            'Accept: application/json',
        ], null, 15, HttpTransport::isLocalDevUrl($requestUrl));
        if ($result['body'] === false) {
            return ['success' => false, 'error' => 'Verbindung fehlgeschlagen: ' . ($result['error'] ?: 'Unbekannter Fehler')];
        }

        $payload = json_decode($result['body'], true);
        if ($result['http_code'] >= 200 && $result['http_code'] < 300 && is_array($payload)) {
            return ['success' => true, 'message' => 'Verbindung erfolgreich. Der API-Key darf Missionen lesen.'];
        }
        $error = is_array($payload['error'] ?? null) ? $payload['error'] : [];
        $message = (string) ($error['message'] ?? ('HTTP ' . $result['http_code']));
        if (!empty($error['request_id'])) {
            $message .= ' (Request-ID: ' . $error['request_id'] . ')';
        }
        return ['success' => false, 'error' => $message];
    }

    /**
     * @param array<string, scalar|null> $query
     * @return array{data: mixed, page: array<string, mixed>|null}
     */
    private static function request(string $path, array $query = []): array {
        if (!self::isEnabled()) {
            throw new \RuntimeException('UAV-BOS-Integration ist nicht aktiviert.');
        }

        $config = self::getConfig();
        $url = $config['api_url'] . '/v1/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $result = HttpTransport::request($url, 'GET', [
            'X-API-Key: ' . $config['api_token'],
            'Accept: application/json',
        ], null, 15, HttpTransport::isLocalDevUrl($url));

        if ($result['body'] === false) {
            throw new \RuntimeException('UAV-BOS-Anfrage fehlgeschlagen: ' . $result['error']);
        }

        $payload = json_decode($result['body'], true);
        if ($result['http_code'] < 200 || $result['http_code'] >= 300 || !is_array($payload)) {
            $error = is_array($payload['error'] ?? null) ? $payload['error'] : [];
            $message = trim((string) ($error['message'] ?? 'UAV-BOS-Anfrage fehlgeschlagen.'));
            $requestId = trim((string) ($error['request_id'] ?? ''));
            if ($requestId !== '') {
                $message .= ' (Request-ID: ' . $requestId . ')';
            }
            error_log('UAV-BOS API error HTTP ' . $result['http_code'] . ': ' . $message);
            throw new UavBosApiException($message, $result['http_code'], (string) ($error['code'] ?? ''), $requestId);
        }

        return [
            'data' => $payload['data'] ?? null,
            'page' => is_array($payload['page'] ?? null) ? $payload['page'] : null,
        ];
    }

    /**
     * Request a non-JSON-envelope API response such as a mission track export.
     *
     * @param array<string, scalar|null> $query
     */
    private static function requestFile(string $path, array $query = []): string {
        if (!self::isEnabled()) {
            throw new \RuntimeException('UAV-BOS-Integration ist nicht aktiviert.');
        }

        $config = self::getConfig();
        $url = $config['api_url'] . '/v1/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $result = HttpTransport::request($url, 'GET', [
            'X-API-Key: ' . $config['api_token'],
            'Accept: application/geo+json, application/json',
        ], null, 30, HttpTransport::isLocalDevUrl($url));

        if ($result['body'] === false) {
            throw new \RuntimeException('UAV-BOS-Dateiexport fehlgeschlagen: ' . $result['error']);
        }
        if ($result['http_code'] < 200 || $result['http_code'] >= 300) {
            $payload = json_decode($result['body'], true);
            $error = is_array($payload['error'] ?? null) ? $payload['error'] : [];
            $message = trim((string) ($error['message'] ?? 'UAV-BOS-Dateiexport fehlgeschlagen.'));
            $requestId = trim((string) ($error['request_id'] ?? ''));
            if ($requestId !== '') {
                $message .= ' (Request-ID: ' . $requestId . ')';
            }
            error_log('UAV-BOS export error HTTP ' . $result['http_code'] . ': ' . $message);
            throw new UavBosApiException($message, $result['http_code'], (string) ($error['code'] ?? ''), $requestId);
        }
        return $result['body'];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function listAll(string $path): array {
        $items = [];
        $offset = 0;
        do {
            $response = self::request($path, ['limit' => 1000, 'offset' => $offset]);
            $pageItems = is_array($response['data']) ? $response['data'] : [];
            foreach ($pageItems as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
            $page = $response['page'] ?? [];
            $hasMore = !empty($page['has_more']);
            $offset += count($pageItems);
        } while ($hasMore && $pageItems !== []);

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function getMissions(): array {
        $missions = self::listAll('missions');
        usort($missions, static function (array $left, array $right): int {
            $leftActive = in_array($left['status'] ?? null, ['active', 'paused'], true);
            $rightActive = in_array($right['status'] ?? null, ['active', 'paused'], true);
            if ($leftActive !== $rightActive) {
                return $leftActive ? -1 : 1;
            }
            return strcmp((string) ($right['started_at'] ?? ''), (string) ($left['started_at'] ?? ''));
        });
        return $missions;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function getDrones(): array {
        return array_values(array_filter(self::listAll('devices'), static function (array $device): bool {
            return ($device['device_type'] ?? null) === 'drone';
        }));
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getMission(string $missionId): ?array {
        try {
            $response = self::request('missions/' . rawurlencode($missionId));
            return is_array($response['data']) ? $response['data'] : null;
        } catch (UavBosApiException $e) {
            if (in_array($e->getHttpStatus(), [403, 404], true)) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function getMissionDrones(string $missionId): array {
        $response = self::request('missions/' . rawurlencode($missionId) . '/devices');
        $devices = is_array($response['data']) ? $response['data'] : [];
        return array_values(array_filter($devices, static function ($device): bool {
            return is_array($device)
                && ($device['device_type'] ?? null) === 'drone'
                && !empty($device['device']['id']);
        }));
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getLatestTelemetry(string $deviceId): ?array {
        try {
            $response = self::request('devices/' . rawurlencode($deviceId) . '/telemetry/latest');
            return is_array($response['data']) ? $response['data'] : null;
        } catch (UavBosApiException $e) {
            if (in_array($e->getHttpStatus(), [403, 404], true)) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function getMissionFlightbooks(string $missionId): array {
        $flightbooks = array_filter(self::listAll('flightbooks'), static function (array $flightbook) use ($missionId): bool {
            return ($flightbook['mission']['id'] ?? null) === $missionId;
        });
        usort($flightbooks, static function (array $left, array $right): int {
            return strcmp((string) ($left['started_at'] ?? ''), (string) ($right['started_at'] ?? ''));
        });
        return array_values($flightbooks);
    }

    /**
     * Get all mission tracks as an RFC 7946 GeoJSON feature collection.
     *
     * @return array<string, mixed>|null
     */
    public static function getMissionTracksGeoJson(string $missionId): ?array {
        $body = self::requestFile('missions/' . rawurlencode($missionId) . '/tracks/export', [
            'format' => 'geojson',
        ]);
        $geoJson = json_decode($body, true);
        if (!is_array($geoJson) || !isset($geoJson['type'])) {
            error_log('UAV-BOS track export did not contain valid GeoJSON.');
            return null;
        }
        return $geoJson;
    }

    public static function getMaxHeight(string $deviceId, string $start, string $end): ?float {
        if ($start === '' || $end === '') {
            return null;
        }
        $maxHeight = null;
        $offset = 0;
        do {
            $response = self::request('devices/' . rawurlencode($deviceId) . '/telemetry/history', [
                'start' => $start,
                'end' => $end,
                'limit' => 10000,
                'offset' => $offset,
            ]);
            $samples = is_array($response['data']) ? $response['data'] : [];
            foreach ($samples as $sample) {
                $height = $sample['altitude']['height_m'] ?? null;
                if (is_numeric($height)) {
                    $maxHeight = $maxHeight === null ? (float) $height : max($maxHeight, (float) $height);
                }
            }
            $page = $response['page'] ?? [];
            $hasMore = !empty($page['has_more']);
            $offset += count($samples);
        } while ($hasMore && $samples !== []);
        return $maxHeight;
    }

    public static function toLocalTime(?string $isoUtc): string {
        if (empty($isoUtc)) {
            return '—';
        }
        try {
            return (new \DateTimeImmutable($isoUtc))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                ->format('d.m.Y H:i');
        } catch (\Exception $e) {
            return $isoUtc;
        }
    }
}

class UavBosApiException extends \RuntimeException {
    private $httpStatus;
    private $errorCode;
    private $requestId;

    public function __construct(string $message, int $httpStatus, string $errorCode = '', string $requestId = '') {
        parent::__construct($message, $httpStatus);
        $this->httpStatus = $httpStatus;
        $this->errorCode = $errorCode;
        $this->requestId = $requestId;
    }

    public function getHttpStatus(): int {
        return $this->httpStatus;
    }

    public function getErrorCode(): string {
        return $this->errorCode;
    }

    public function getRequestId(): string {
        return $this->requestId;
    }
}
