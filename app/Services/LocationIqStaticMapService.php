<?php
namespace App\Services;

use App\Utils\HttpTransport;

/**
 * Draws UAV-BOS GeoJSON tracks on a map of LocationIQ Static Maps for dompdf.
 *
 * LocationIQ only gets the map section, not the tracks. It would also draw just one line per map.
 */
class LocationIqStaticMapService {
    private const MAX_IMAGE_BYTES = 8_000_000;
    private const IMAGE_WIDTH = 800;
    private const IMAGE_HEIGHT = 420;
    private const ENDPOINT_JUMP_CHECK_POINTS = 200;
    private const ENDPOINT_JUMP_THRESHOLD_M = 100.0;
    private const OVERLAY_SCALE = 3;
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
        if (!function_exists('imagecreatefromstring')) {
            self::$lastError = 'Die PHP-Erweiterung "gd" fehlt.';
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
        ];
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
        $image = self::drawLines($result['body'], $lines, $centerLatitude, $centerLongitude, $zoom);
        if ($image === null) {
            self::$lastError = 'Die Flugwege konnten nicht auf die Karte gezeichnet werden.';
            return null;
        }
        return 'data:image/png;base64,' . base64_encode($image);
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
        // Rounded like in the request, so that lines and map match
        $centerLatitude = round(($minLatitude + $maxLatitude) / 2, 6);
        $centerLongitude = round(($minLongitude + $maxLongitude) / 2, 6);

        $longitudeFraction = max(($maxLongitude - $minLongitude) / 360, 0.00001);
        $latitudeFraction = max(abs(self::mercator($maxLatitude) - self::mercator($minLatitude)) / 2, 0.00001);
        $scale = min(self::IMAGE_WIDTH * 0.85 / (256 * $longitudeFraction), self::IMAGE_HEIGHT * 0.85 / (256 * $latitudeFraction));
        $zoom = (int) floor(log($scale, 2));
        return [$centerLatitude, $centerLongitude, max(1, min(18, $zoom))];
    }

    /**
     * Draw all lines with a green start and a red end point.
     *
     * @param array<int, array<int, array{0: float, 1: float}>> $lines
     */
    private static function drawLines(string $png, array $lines, float $centerLatitude, float $centerLongitude, int $zoom): ?string {
        $map = @imagecreatefromstring($png);
        if ($map === false) {
            return null;
        }
        imagepalettetotruecolor($map);
        $width = imagesx($map);
        $height = imagesy($map);

        // Drawn larger and scaled down, because GD does not smooth thick lines
        $scale = self::OVERLAY_SCALE;
        $overlay = imagecreatetruecolor($width * $scale, $height * $scale);
        imagealphablending($overlay, false);
        imagefill($overlay, 0, 0, imagecolorallocatealpha($overlay, 255, 255, 255, 127));

        // Web Mercator, the same projection as the map tiles (256 px per tile)
        $worldSize = 256 * (2 ** $zoom);
        $centerY = self::mercator($centerLatitude);
        $toPixel = static function (array $point) use ($scale, $width, $height, $worldSize, $centerLongitude, $centerY): array {
            return [
                (int) round($scale * ($width / 2 + ($point[0] - $centerLongitude) / 360 * $worldSize)),
                (int) round($scale * ($height / 2 - (self::mercator($point[1]) - $centerY) / 2 * $worldSize)),
            ];
        };

        $blue = imagecolorallocate($overlay, 21, 101, 192);
        $white = imagecolorallocate($overlay, 255, 255, 255);
        $thickness = 3 * $scale;
        imagesetthickness($overlay, $thickness);
        foreach ($lines as $line) {
            $previous = null;
            $previousPoint = null;
            foreach ($line as $point) {
                $pixel = $toPixel($point);
                if ($pixel === $previous) {
                    $previousPoint = $point;
                    continue;
                }
                // A long jump is missing data, not a flight in a straight line
                if ($previous !== null && self::distanceMeters($previousPoint, $point) <= self::ENDPOINT_JUMP_THRESHOLD_M) {
                    imageline($overlay, $previous[0], $previous[1], $pixel[0], $pixel[1], $blue);
                }
                imagefilledellipse($overlay, $pixel[0], $pixel[1], $thickness, $thickness, $blue);
                $previous = $pixel;
                $previousPoint = $point;
            }
        }
        foreach ([[46, 125, 50, true], [198, 40, 40, false]] as [$red, $green, $blueValue, $isStart]) {
            $color = imagecolorallocate($overlay, $red, $green, $blueValue);
            foreach ($lines as $line) {
                [$x, $y] = $toPixel($isStart ? $line[0] : $line[count($line) - 1]);
                $size = ($isStart ? 14 : 10) * $scale; // both stay visible at the same place
                imagefilledellipse($overlay, $x, $y, $size + 3 * $scale, $size + 3 * $scale, $white);
                imagefilledellipse($overlay, $x, $y, $size, $size, $color);
            }
        }

        imagealphablending($map, true);
        imagecopyresampled($map, $overlay, 0, 0, 0, 0, $width, $height, $width * $scale, $height * $scale);
        ob_start();
        $written = imagepng($map);
        $image = (string) ob_get_clean();
        return $written && $image !== '' ? $image : null;
    }

    /**
     * Web Mercator latitude, -1 to 1
     */
    private static function mercator(float $latitude): float {
        return log(tan(M_PI / 4 + deg2rad($latitude) / 2)) / M_PI;
    }

    private static function shorten(string $message): string {
        return function_exists('mb_substr') ? mb_substr($message, 0, 500) : substr($message, 0, 500);
    }

    private static function sanitizeError(string $message): string {
        $message = preg_replace('/([?&](?:key|api[_-]?key|token)=)[^&\s]+/i', '$1[redacted]', $message) ?? $message;
        return preg_replace('/\b(?:lic_live_|[A-Za-z0-9_-]{24,})[A-Za-z0-9_-]*\b/', '[redacted]', $message) ?? $message;
    }
}
