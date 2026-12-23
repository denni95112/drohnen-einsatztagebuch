<?php
namespace App\Services;

use App\Utils\HttpTransport;

/**
 * Client for the optional UAV-BOS Customer API. It only reads, except for ending the mission of a completed operation.
 */
class UavBosApiService {
    private const PLACEHOLDER_TOKEN = 'TOKEN';
    private const PLACEHOLDER_URL = 'URL';
    private static $timeout = 15;

    /**
     * Live requests repeat every few seconds, they must not wait long for a slow service.
     */
    public static function setTimeout(int $seconds): void {
        self::$timeout = $seconds;
    }

    private const UNKNOWN_ID = '00000000-0000-0000-0000-000000000000';

    /**
     * Needed scopes with a request that shows whether the key has them: a missing scope
     * gives 403. For the unknown ID an allowed request gives 404.
     */
    private const SCOPE_CHECKS = [
        'missions:read' => ['missions?limit=1', 'Missionen'],
        'devices:read' => ['devices?limit=1', 'Drohnen'],
        'telemetry:read' => ['devices/' . self::UNKNOWN_ID . '/telemetry/latest', 'Flughöhen'],
        'flightbooks:read' => ['flightbooks?limit=1', 'Flugbücher im PDF'],
        'missions:export' => ['missions/' . self::UNKNOWN_ID . '/tracks', 'Flugroute im PDF'],
    ];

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
     * Accept a pasted API URL with or without /v1, also the address of the API documentation.
     */
    public static function normalizeBaseUrl(string $url): string {
        $url = rtrim(trim($url), '/');
        return preg_replace('#/(v1|docs)$#i', '', $url) ?? $url;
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

        $missing = [];
        foreach (self::SCOPE_CHECKS as $scope => [$path, $purpose]) {
            $requestUrl = $url . '/v1/' . $path;
            $result = HttpTransport::request($requestUrl, 'GET', [
                'X-API-Key: ' . $token,
                'Accept: application/json',
            ], null, 15, HttpTransport::isLocalDevUrl($requestUrl));
            if ($result['body'] === false) {
                return ['success' => false, 'error' => 'Verbindung fehlgeschlagen: ' . ($result['error'] ?: 'Unbekannter Fehler')];
            }

            $payload = json_decode($result['body'], true);
            $error = is_array($payload['error'] ?? null) ? $payload['error'] : [];
            if ($result['http_code'] === 403) {
                $missing[] = $scope . ' (' . $purpose . ')';
                continue;
            }
            $isUnknownId = strpos($path, self::UNKNOWN_ID) !== false
                && $result['http_code'] === 404 && ($error['code'] ?? '') === 'not_found';
            if (!$isUnknownId && ($result['http_code'] < 200 || $result['http_code'] >= 300 || !is_array($payload))) {
                $message = (string) ($error['message'] ?? ('Die Adresse antwortet nicht wie UAV-BOS (HTTP ' . $result['http_code'] . ').'));
                if (!empty($error['request_id'])) {
                    $message .= ' (Request-ID: ' . $error['request_id'] . ')';
                }
                return ['success' => false, 'error' => $message];
            }
        }
        if ($missing !== []) {
            return ['success' => false, 'error' => 'Der API-Key ist gültig, ihm fehlen aber Rechte: ' . implode(', ', $missing) . '.'];
        }
        // Weather is optional, so a missing scope is no error
        $weatherUrl = $url . '/v1/weather-stations?limit=1';
        $weather = HttpTransport::request($weatherUrl, 'GET', [
            'X-API-Key: ' . $token,
            'Accept: application/json',
        ], null, 15, HttpTransport::isLocalDevUrl($weatherUrl));
        // Also optional. There is no mission with this ID, so nothing changes
        $missionUrl = $url . '/v1/missions/' . self::UNKNOWN_ID;
        $write = HttpTransport::request($missionUrl, 'PATCH', [
            'X-API-Key: ' . $token,
            'Accept: application/json',
            'Content-Type: application/json',
        ], '{"status":"completed"}', 15, HttpTransport::isLocalDevUrl($missionUrl));
        return ['success' => true, 'message' => 'Verbindung erfolgreich. Der API-Key hat alle nötigen Rechte.'
            . ($write['http_code'] === 403 ? ' Um Missionen beim Abschluss eines Einsatzes zu beenden, fehlt noch das Recht missions:write.' : '')
            . ($weather['http_code'] === 403 ? ' Für Wetterdaten fehlt noch das Recht weather:read.' : '')];
    }

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null $change Fields to change (PATCH), null = only read
     * @return array{data: mixed, page: array<string, mixed>|null}
     */
    private static function request(string $path, array $query = [], ?array $change = null): array {
        if (!self::isEnabled()) {
            throw new \RuntimeException('UAV-BOS-Integration ist nicht aktiviert.');
        }

        $config = self::getConfig();
        $url = $config['api_url'] . '/v1/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = ['X-API-Key: ' . $config['api_token'], 'Accept: application/json'];
        if ($change !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $result = HttpTransport::request($url, $change === null ? 'GET' : 'PATCH', $headers,
            $change === null ? null : json_encode($change), self::$timeout, HttpTransport::isLocalDevUrl($url));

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
            if ($e->getHttpStatus() === 404) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Drones of a mission. Guest drones have no device record, so no telemetry either.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getMissionDrones(string $missionId): array {
        return array_values(array_filter(self::listAll('missions/' . rawurlencode($missionId) . '/devices'), static function (array $device): bool {
            return ($device['device_type'] ?? null) === 'drone' || ($device['assignment_type'] ?? null) === 'guest_drone';
        }));
    }

    /**
     * Null if there is no telemetry or if the drone belongs to another unit (404).
     *
     * @return array<string, mixed>|null
     */
    public static function getLatestTelemetry(string $deviceId): ?array {
        try {
            $response = self::request('devices/' . rawurlencode($deviceId) . '/telemetry/latest');
            return is_array($response['data']) ? $response['data'] : null;
        } catch (UavBosApiException $e) {
            if ($e->getHttpStatus() === 404) {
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
     * @return array<int, array<string, mixed>>
     */
    public static function getWeatherStations(): array {
        return self::listAll('weather-stations');
    }

    /**
     * Newest reading first
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getWeatherReadings(string $stationId, int $limit = 1, ?string $start = null, ?string $end = null): array {
        $response = self::request('weather-stations/' . rawurlencode($stationId) . '/readings', array_filter([
            'start' => $start,
            'end' => $end,
            'limit' => $limit,
        ], static function ($value): bool {
            return $value !== null;
        }));
        return is_array($response['data']) ? array_values(array_filter($response['data'], 'is_array')) : [];
    }

    /**
     * Get the drone tracks of a mission as an RFC 7946 GeoJSON feature collection.
     * Without "sources" the export also contains the tracks of helpers, users and vehicles.
     *
     * @return array<string, mixed>|null
     */
    public static function getMissionTracksGeoJson(string $missionId): ?array {
        try {
            $body = self::requestFile('missions/' . rawurlencode($missionId) . '/tracks/export', [
                'format' => 'geojson',
                'sources' => 'drones',
            ]);
        } catch (UavBosApiException $e) {
            if ($e->getHttpStatus() === 404) {
                return null;
            }
            throw $e;
        }
        $geoJson = json_decode($body, true);
        if (!is_array($geoJson) || !isset($geoJson['type'])) {
            error_log('UAV-BOS track export did not contain valid GeoJSON.');
            return null;
        }
        // "drones" also contains the remote controls, which are the positions of the pilots
        if (is_array($geoJson['features'] ?? null)) {
            $geoJson['features'] = array_values(array_filter($geoJson['features'], static function ($feature): bool {
                return ($feature['properties']['category'] ?? null) !== 'controller';
            }));
            if ($geoJson['features'] === []) {
                return null;
            }
        }
        return $geoJson;
    }

    /**
     * Height above the take-off point in metres.
     *
     * UAV-BOS documents "height_m" as this height, but delivers the height above the ellipsoid there (about 43 m more
     * at the North Sea). The height above the take-off point is in "elevation_m", 0 on the ground. If UAV-BOS corrects
     * that one day, "height_m" is the smaller value.
     *
     * @param array<string, mixed>|null $sample
     */
    public static function getHeight(?array $sample): ?float {
        $elevation = $sample['altitude']['elevation_m'] ?? null;
        $height = $sample['altitude']['height_m'] ?? null;
        if (!is_numeric($elevation)) {
            return null;
        }
        return is_numeric($height) && $height >= 0 && $height < $elevation ? (float) $height : (float) $elevation;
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
                $height = self::getHeight($sample);
                if ($height !== null) {
                    $maxHeight = $maxHeight === null ? $height : max($maxHeight, $height);
                }
            }
            $page = $response['page'] ?? [];
            $hasMore = !empty($page['has_more']);
            $offset += count($samples);
        } while ($hasMore && $samples !== []);
        return $maxHeight;
    }

    /**
     * End a mission. Nothing happens if it has already ended.
     *
     * @param string $endedAt Local time
     * @throws \RuntimeException if the mission is still running
     */
    public static function completeMission(string $missionId, string $endedAt): void {
        $mission = self::getMission($missionId);
        if ($mission === null || in_array($mission['status'] ?? null, ['completed', 'cancelled'], true)) {
            return;
        }
        $change = [
            'status' => 'completed',
            'ended_at' => (new \DateTimeImmutable($endedAt))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ];
        $path = 'missions/' . rawurlencode($missionId);
        try {
            self::request($path, [], $change);
        } catch (UavBosApiException $e) {
            // A second attempt does no harm, the change is the same
            if ($e->getHttpStatus() < 500) {
                throw $e;
            }
            sleep(1);
            self::request($path, [], $change);
        }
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
