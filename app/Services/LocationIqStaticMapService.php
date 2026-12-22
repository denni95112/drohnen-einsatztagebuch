<?php
namespace App\Services;

use App\Utils\HttpTransport;

/**
 * Renders UAV-BOS GeoJSON tracks through LocationIQ Static Maps for dompdf.
 */
class LocationIqStaticMapService {
    private const MAX_POINTS_PER_LINE = 120;
    private const MAX_IMAGE_BYTES = 8_000_000;
    private const IMAGE_WIDTH = 800;
    private const IMAGE_HEIGHT = 420;
    private const ENDPOINT_JUMP_CHECK_POINTS = 200;
    private const ENDPOINT_JUMP_THRESHOLD_M = 100.0;
    private static $lastError = null;

    /**
     * @param array<string, mixed> $geoJson
     */
    public static function renderRouteMap(array $geoJson): ?string {
        self::$lastError = null;
        $key = self::getApiKey();
        if ($key === null) {
            self::$lastError = 'LocationIQ API-Key fehlt.';
            return null;
        }

        $lines = self::extractLines($geoJson);
        if ($lines === []) {
            self::$lastError = 'Die exportierten Trackdaten enthalten keine gültigen Linien.';
            return null;
        }

        [$centerLatitude, $centerLongitude, $zoom] = self::getView($lines);
        $query = [
            'key=' . rawurlencode($key),
            'center=' . rawurlencode($centerLatitude . ',' . $centerLongitude),
            'zoom=' . $zoom,
            'size=' . self::IMAGE_WIDTH . 'x' . self::IMAGE_HEIGHT,
            'format=png',
            'maptype=streets',
            'linejoin=round',
            'linecap=round',
        ];
        foreach ($lines as $line) {
            $encoded = self::encodePolyline(self::reduceLine($line));
            if ($encoded !== '') {
                $query[] = 'path=' . rawurlencode('color:0x1565c0|weight:3|enc:' . $encoded);
            }
        }

        $start = $lines[0][0];
        $lastLine = $lines[count($lines) - 1];
        $end = $lastLine[count($lastLine) - 1];
        $query[] = 'markers=' . rawurlencode('icon:large-green-cutout|' . $start[1] . ',' . $start[0]);
        $query[] = 'markers=' . rawurlencode('icon:large-red-cutout|' . $end[1] . ',' . $end[0]);

        $result = HttpTransport::request(
            'https://maps.locationiq.com/v3/staticmap?' . implode('&', $query),
            'GET',
            ['Accept: image/png', 'User-Agent: Drohnen-Einsatztagebuch/1.0'],
            null,
            30
        );
        if ($result['body'] === false) {
            self::$lastError = 'LocationIQ-Anfrage fehlgeschlagen: ' . self::sanitizeError($result['error'] ?: 'Unbekannter Fehler');
            return null;
        }
        if ($result['http_code'] < 200 || $result['http_code'] >= 300) {
            $body = (string) $result['body'];
            $providerMessage = substr($body, 0, 8) === "\x89PNG\r\n\x1a\n"
                ? ''
                : self::sanitizeError(trim(strip_tags($body)));
            self::$lastError = 'LocationIQ antwortete mit HTTP ' . $result['http_code']
                . ($providerMessage !== '' ? ': ' . self::shorten($providerMessage) : '.');
            return null;
        }
        if (strlen($result['body']) > self::MAX_IMAGE_BYTES || substr($result['body'], 0, 8) !== "\x89PNG\r\n\x1a\n") {
            self::$lastError = 'LocationIQ lieferte keine gültige PNG-Karte.';
            return null;
        }
        return 'data:image/png;base64,' . base64_encode($result['body']);
    }

    public static function isConfigured(): bool {
        return self::getApiKey() !== null;
    }

    public static function getLastError(): ?string {
        return self::$lastError;
    }

    private static function getApiKey(): ?string {
        static $key = null;
        static $loaded = false;
        if ($loaded) {
            return $key;
        }
        $loaded = true;
        $configPath = dirname(__DIR__, 2) . '/config/config.php';
        if (!is_file($configPath)) {
            return null;
        }
        $config = include $configPath;
        $candidate = is_array($config) && is_array($config['locationiq'] ?? null)
            ? trim((string) ($config['locationiq']['api_key'] ?? ''))
            : '';
        return ($candidate === '' || $candidate === 'YOUR_LOCATIONIQ_API_KEY') ? null : ($key = $candidate);
    }

    /**
     * @param array<string, mixed> $geoJson
     * @return array<int, array<int, array{0: float, 1: float}>>
     */
    private static function extractLines(array $geoJson): array {
        $features = ($geoJson['type'] ?? null) === 'FeatureCollection'
            ? ($geoJson['features'] ?? []) : [['geometry' => $geoJson]];
        $lines = [];
        foreach ($features as $feature) {
            $geometry = is_array($feature) ? ($feature['geometry'] ?? null) : null;
            if (!is_array($geometry)) {
                continue;
            }
            $coordinates = $geometry['coordinates'] ?? null;
            $parts = ($geometry['type'] ?? null) === 'MultiLineString' && is_array($coordinates)
                ? $coordinates : [$coordinates];
            foreach ($parts as $part) {
                $line = self::sanitizeLine($part);
                if (count($line) >= 2) {
                    $lines[] = $line;
                }
            }
        }
        return $lines;
    }

    /**
     * @param mixed $coordinates
     * @return array<int, array{0: float, 1: float}>
     */
    private static function sanitizeLine($coordinates): array {
        if (!is_array($coordinates)) {
            return [];
        }
        $line = [];
        foreach ($coordinates as $point) {
            if (!is_array($point) || !isset($point[0], $point[1]) || !is_numeric($point[0]) || !is_numeric($point[1])) {
                continue;
            }
            $longitude = (float) $point[0];
            $latitude = (float) $point[1];
            if ($longitude >= -180 && $longitude <= 180 && $latitude >= -85 && $latitude <= 85) {
                $line[] = [$longitude, $latitude];
            }
        }
        return self::discardEndpointJumps($line);
    }

    /**
     * Remove GPS outliers at either end of a track. An early jump means the
     * initial segment is wrong; a late jump means the trailing segment is
     * wrong. Inspect up to 200 points at each end.
     *
     * @param array<int, array{0: float, 1: float}> $line
     * @return array<int, array{0: float, 1: float}>
     */
    private static function discardEndpointJumps(array $line): array {
        $limit = min(self::ENDPOINT_JUMP_CHECK_POINTS, count($line));
        for ($index = 1; $index < $limit; $index++) {
            if (self::distanceMeters($line[$index - 1], $line[$index]) > self::ENDPOINT_JUMP_THRESHOLD_M) {
                $line = array_slice($line, $index);
                break;
            }
        }

        $start = max(1, count($line) - self::ENDPOINT_JUMP_CHECK_POINTS);
        for ($index = count($line) - 1; $index >= $start; $index--) {
            if (self::distanceMeters($line[$index - 1], $line[$index]) > self::ENDPOINT_JUMP_THRESHOLD_M) {
                return array_slice($line, 0, $index);
            }
        }
        return $line;
    }

    /**
     * @param array{0: float, 1: float} $first Longitude, latitude
     * @param array{0: float, 1: float} $second Longitude, latitude
     */
    private static function distanceMeters(array $first, array $second): float {
        $latitudeDelta = deg2rad($second[1] - $first[1]);
        $longitudeDelta = deg2rad($second[0] - $first[0]);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($first[1])) * cos(deg2rad($second[1])) * sin($longitudeDelta / 2) ** 2;
        return 6_371_000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * @param array<int, array<int, array{0: float, 1: float}>> $lines
     * @return array{0: float, 1: float, 2: int}
     */
    private static function getView(array $lines): array {
        $longitudes = [];
        $latitudes = [];
        foreach ($lines as $line) {
            foreach ($line as [$longitude, $latitude]) {
                $longitudes[] = $longitude;
                $latitudes[] = $latitude;
            }
        }
        $minLongitude = min($longitudes);
        $maxLongitude = max($longitudes);
        $minLatitude = min($latitudes);
        $maxLatitude = max($latitudes);
        $centerLatitude = ($minLatitude + $maxLatitude) / 2;
        $centerLongitude = ($minLongitude + $maxLongitude) / 2;

        $longitudeFraction = max(($maxLongitude - $minLongitude) / 360, 0.00001);
        $mercator = static function (float $latitude): float {
            return log(tan(M_PI / 4 + deg2rad($latitude) / 2)) / M_PI;
        };
        $latitudeFraction = max(abs($mercator($maxLatitude) - $mercator($minLatitude)) / 2, 0.00001);
        $scale = min(self::IMAGE_WIDTH * 0.85 / (256 * $longitudeFraction), self::IMAGE_HEIGHT * 0.85 / (256 * $latitudeFraction));
        $zoom = (int) floor(log($scale, 2));
        return [$centerLatitude, $centerLongitude, max(1, min(18, $zoom))];
    }

    /**
     * @param array<int, array{0: float, 1: float}> $line
     * @return array<int, array{0: float, 1: float}>
     */
    private static function reduceLine(array $line): array {
        if (count($line) <= self::MAX_POINTS_PER_LINE) {
            return $line;
        }
        $result = [];
        $step = (count($line) - 1) / (self::MAX_POINTS_PER_LINE - 1);
        for ($i = 0; $i < self::MAX_POINTS_PER_LINE; $i++) {
            $result[] = $line[(int) round($i * $step)];
        }
        return $result;
    }

    /**
     * @param array<int, array{0: float, 1: float}> $line
     */
    private static function encodePolyline(array $line): string {
        $result = '';
        $lastLatitude = 0;
        $lastLongitude = 0;
        foreach ($line as [$longitude, $latitude]) {
            $latitude = (int) round($latitude * 1e5);
            $longitude = (int) round($longitude * 1e5);
            $result .= self::encodeSigned($latitude - $lastLatitude) . self::encodeSigned($longitude - $lastLongitude);
            $lastLatitude = $latitude;
            $lastLongitude = $longitude;
        }
        return $result;
    }

    private static function encodeSigned(int $value): string {
        $value <<= 1;
        if ($value < 0) {
            $value = ~$value;
        }
        $encoded = '';
        while ($value >= 0x20) {
            $encoded .= chr((0x20 | ($value & 0x1f)) + 63);
            $value >>= 5;
        }
        return $encoded . chr($value + 63);
    }

    private static function shorten(string $message): string {
        return function_exists('mb_substr') ? mb_substr($message, 0, 500) : substr($message, 0, 500);
    }

    private static function sanitizeError(string $message): string {
        $message = preg_replace('/([?&](?:key|api[_-]?key|token)=)[^&\s]+/i', '$1[redacted]', $message) ?? $message;
        return preg_replace('/\b(?:lic_live_|[A-Za-z0-9_-]{24,})[A-Za-z0-9_-]*\b/', '[redacted]', $message) ?? $message;
    }
}
