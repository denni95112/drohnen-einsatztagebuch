<?php
namespace App\Services;

use App\Models\Dokumentation;
use App\Utils\Database;

/**
 * Positions, batteries, weather and latest log entries of an operation. Answers of UAV-BOS
 * are shared by all viewers, so that many open pages do not cause many requests.
 */
class LiveSituationService {
    private const TELEMETRY_TTL = 8;
    private const DEVICES_TTL = 60;
    private const WEATHER_TTL = 60;
    private const TELEMETRY_MAX_AGE = 120;
    private const WEATHER_MAX_AGE = 1800;
    private const LOG_ENTRIES = 8;
    private const WIND_NAMES = ['Nord', 'Nordost', 'Ost', 'Südost', 'Süd', 'Südwest', 'West', 'Nordwest'];

    /**
     * @param array<string, mixed> $einsatz
     * @return array<string, mixed>
     */
    public static function get(array $einsatz): array {
        $running = empty($einsatz['endzeit']);
        $result = [
            'operation' => [
                'id' => (int) $einsatz['id'],
                'number' => (string) $einsatz['einsatznummer'],
                'type' => (string) $einsatz['einsatzart'],
                'address' => (string) $einsatz['adresse'],
                'latitude' => is_numeric($einsatz['gps_lat'] ?? null) ? (float) $einsatz['gps_lat'] : null,
                'longitude' => is_numeric($einsatz['gps_lng'] ?? null) ? (float) $einsatz['gps_lng'] : null,
                'running' => $running,
                // Calculated here, the clock and time zone of the device may be wrong
                'elapsed_seconds' => max(0, ($running ? time() : (int) strtotime((string) $einsatz['endzeit'])) - (int) strtotime((string) $einsatz['startzeit'])),
                'started_at' => (string) $einsatz['startzeit'],
                'ended_at' => $einsatz['endzeit'] ?: null,
            ],
            'uavbos' => UavBosApiService::isEnabled(),
            'mission_linked' => !empty($einsatz['uavbos_mission_id']),
            'live_visible' => !empty($einsatz['live_visible']),
            'weather_station_id' => $einsatz['weather_station_id'] ?: null,
            'drones' => [],
            'weather' => null,
            'error' => null,
            'entries' => array_map(static function (array $entry): array {
                return ['number' => (int) $entry['zeilennummer'], 'time' => (string) $entry['zeitpunkt'], 'text' => (string) $entry['text']];
            }, array_slice((new Dokumentation())->getByEinsatzId($einsatz['id'], 'DESC'), 0, self::LOG_ENTRIES)),
        ];
        // After the operation nobody may follow the drones any more
        if (!$running || !$result['uavbos']) {
            return $result;
        }
        if ($result['mission_linked']) {
            $drones = self::remember('drones:' . $einsatz['uavbos_mission_id'], self::TELEMETRY_TTL, static function () use ($einsatz): array {
                return self::loadDrones($einsatz['uavbos_mission_id']);
            });
            $result['drones'] = array_map([self::class, 'withAge'], $drones['value'] ?? []);
            $result['error'] = $drones['error'];
        }
        if ($result['weather_station_id'] !== null) {
            $result['weather'] = self::getWeather($result['weather_station_id']);
        }
        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function loadDrones(string $missionId): array {
        $devices = self::remember('devices:' . $missionId, self::DEVICES_TTL, static function () use ($missionId): array {
            return array_map(static function (array $device): array {
                return [
                    'id' => (string) ($device['device']['id'] ?? ''),
                    'name' => trim((string) (($device['name'] ?? null) ?: ($device['device']['name'] ?? null) ?: 'Drohne')),
                ];
            }, UavBosApiService::getMissionDrones($missionId));
        });
        if ($devices['error'] !== null && $devices['value'] === null) {
            throw new \RuntimeException($devices['error']);
        }
        $drones = [];
        foreach ($devices['value'] ?? [] as $device) {
            // Guest drones have no device record, so UAV-BOS gives no telemetry for them
            $sample = $device['id'] !== '' ? UavBosApiService::getLatestTelemetry($device['id']) : null;
            // Without GPS a drone reports the position 0, 0
            $located = !empty($sample['position']['latitude']) && !empty($sample['position']['longitude']);
            $drones[] = [
                'id' => $device['id'],
                'name' => $device['name'],
                'latitude' => $located ? self::number($sample['position']['latitude']) : null,
                'longitude' => $located ? self::number($sample['position']['longitude']) : null,
                'height_m' => self::number($sample['altitude']['height_m'] ?? null, 1),
                'home_distance_m' => self::number($sample['position']['home_distance_m'] ?? null, 0),
                'battery_percent' => self::number($sample['battery']['capacity_percent'] ?? null, 0),
                'remaining_seconds' => self::number($sample['battery']['remaining_flight_time_s'] ?? null, 0),
                'recorded_at' => $sample['recorded_at'] ?? null,
            ];
        }
        return $drones;
    }

    /**
     * "fresh" is false for old samples: a drone that landed yesterday must not look like it is flying.
     */
    private static function withAge(array $drone): array {
        $time = $drone['recorded_at'] !== null ? strtotime($drone['recorded_at']) : false;
        $drone['age_seconds'] = $time !== false ? max(0, time() - $time) : null;
        $drone['fresh'] = $drone['age_seconds'] !== null && $drone['age_seconds'] <= self::TELEMETRY_MAX_AGE;
        return $drone;
    }

    /**
     * Current weather of a station or null
     *
     * @return array<string, mixed>|null
     */
    public static function getWeather(string $stationId): ?array {
        $cached = self::remember('weather:' . $stationId, self::WEATHER_TTL, static function () use ($stationId): array {
            $name = 'Wetterstation';
            foreach (UavBosApiService::getWeatherStations() as $station) {
                if (($station['id'] ?? null) === $stationId) {
                    $name = trim((string) ($station['name'] ?? '')) ?: $name;
                }
            }
            $reading = UavBosApiService::getWeatherReadings($stationId, 1)[0] ?? null;
            return $reading === null ? [] : ['station' => $name] + self::weatherValues($reading);
        });
        if (empty($cached['value'])) {
            return null;
        }
        $weather = $cached['value'];
        $time = strtotime((string) $weather['observed_at']);
        $weather['age_seconds'] = $time !== false ? max(0, time() - $time) : null;
        $weather['stale'] = $weather['age_seconds'] === null || $weather['age_seconds'] > self::WEATHER_MAX_AGE;
        return $weather;
    }

    /**
     * @param array<string, mixed> $reading
     * @return array<string, mixed>
     */
    public static function weatherValues(array $reading): array {
        $direction = self::number($reading['wind_dir_deg'] ?? null, 0);
        return [
            'observed_at' => $reading['observed_at'] ?? null,
            'temperature_c' => self::number($reading['temperature_c'] ?? null, 1),
            'humidity' => self::number($reading['humidity'] ?? null, 0),
            'pressure_hpa' => self::number($reading['pressure_hpa'] ?? null, 0),
            'wind_ms' => self::number($reading['wind_speed_ms'] ?? null, 1),
            'gust_ms' => self::number($reading['wind_gust_ms'] ?? null, 1),
            'wind_direction_deg' => $direction,
            'wind_direction' => $direction === null ? null : self::WIND_NAMES[(int) round($direction / 45) % 8],
            'rain_mm_h' => self::number($reading['rain_mm_h'] ?? null, 1),
        ];
    }

    /**
     * One line for the log, e.g. "Wetter (Wache): 8,4 °C, Wind 5,2 m/s aus Südwest, Böen 9,1 m/s"
     *
     * @param array<string, mixed> $weather
     */
    public static function describeWeather(array $weather): string {
        $format = static function ($value, int $decimals): string {
            return number_format((float) $value, $decimals, ',', '');
        };
        $parts = [];
        if ($weather['temperature_c'] !== null) {
            $parts[] = $format($weather['temperature_c'], 1) . ' °C';
        }
        if ($weather['wind_ms'] !== null) {
            $parts[] = $weather['wind_ms'] < 0.1 ? 'windstill'
                : 'Wind ' . $format($weather['wind_ms'], 1) . ' m/s' . ($weather['wind_direction'] !== null ? ' aus ' . $weather['wind_direction'] : '');
        }
        if (!empty($weather['gust_ms'])) {
            $parts[] = 'Böen ' . $format($weather['gust_ms'], 1) . ' m/s';
        }
        if ($weather['humidity'] !== null) {
            $parts[] = 'Luftfeuchte ' . $format($weather['humidity'], 0) . ' %';
        }
        if (!empty($weather['rain_mm_h'])) {
            $parts[] = 'Regen ' . $format($weather['rain_mm_h'], 1) . ' mm/h';
        }
        return 'Wetter (' . ($weather['station'] ?? 'Wetterstation') . '): ' . ($parts === [] ? 'keine Messwerte' : implode(', ', $parts));
    }

    /**
     * Cached answer. Only one request at a time loads a new one, the others get the old value.
     *
     * @return array{value: mixed, error: string|null}
     */
    private static function remember(string $key, int $ttl, callable $load): array {
        $db = Database::getInstance()->getConnection();
        $now = time();
        $read = static function () use ($db, $key): ?array {
            $stmt = $db->prepare('SELECT value, fetched_at FROM uavbos_cache WHERE cache_key = ?');
            $stmt->execute([$key]);
            return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        };
        $row = $read();
        if ($row === null || (int) $row['fetched_at'] <= $now - $ttl) {
            $db->prepare('INSERT OR IGNORE INTO uavbos_cache (cache_key, value, fetched_at) VALUES (?, NULL, 0)')->execute([$key]);
            // Whoever changes the row has the job to load the new value
            $claim = $db->prepare('UPDATE uavbos_cache SET fetched_at = ? WHERE cache_key = ? AND fetched_at <= ?');
            $claim->execute([$now, $key, $now - $ttl]);
            if ($claim->rowCount() === 1) {
                try {
                    $entry = ['value' => $load(), 'error' => null];
                } catch (\RuntimeException $e) {
                    error_log('UAV-BOS live: ' . $e->getMessage());
                    // No old positions together with an error, they would look current
                    $entry = ['value' => null, 'error' => $e->getMessage()];
                }
                $db->prepare('UPDATE uavbos_cache SET value = ? WHERE cache_key = ?')->execute([json_encode($entry), $key]);
                $db->prepare('DELETE FROM uavbos_cache WHERE fetched_at < ?')->execute([$now - 86400]);
                return $entry;
            }
            $row = $read();
        }
        $entry = json_decode((string) ($row['value'] ?? ''), true);
        return is_array($entry) ? $entry + ['value' => null, 'error' => null] : ['value' => null, 'error' => null];
    }

    private static function number($value, int $decimals = 6): ?float {
        return is_numeric($value) ? round((float) $value, $decimals) : null;
    }
}
