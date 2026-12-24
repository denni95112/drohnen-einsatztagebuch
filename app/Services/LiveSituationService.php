<?php
namespace App\Services;

use App\Models\Dokumentation;
use App\Models\Stream;
use App\Utils\Database;

/**
 * Positions, batteries, weather and latest log entries of an operation. Answers of UAV-BOS
 * are shared by all viewers, so that many open pages do not cause many requests.
 */
class LiveSituationService {
    private const TELEMETRY_TTL = 8;
    private const DEVICES_TTL = 60;
    private const WEATHER_TTL = 60;
    private const ERROR_TTL = 6;
    private const REQUEST_TIMEOUT = 5;
    private const DRONES_BUDGET = 12; // seconds for the telemetry of all drones
    private const TELEMETRY_MAX_AGE = 120;
    private const WEATHER_MAX_AGE = 1800;
    private const LOG_ENTRIES = 8;
    private const WIND_NAMES = ['Nord', 'Nordost', 'Ost', 'Südost', 'Süd', 'Südwest', 'West', 'Nordwest'];

    /**
     * "loading": another request is just getting the first answer, so nothing is known yet.
     * Reasons of errors stay in the server log, viewers without login get this data too.
     *
     * @param array<string, mixed> $einsatz
     * @return array<string, mixed>
     */
    public static function get(array $einsatz, bool $withDrones = true, bool $withStreams = false): array {
        UavBosApiService::setTimeout(self::REQUEST_TIMEOUT);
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
            'weather_station_id' => $einsatz['weather_station_id'] ?: null,
            'drones' => [],
            'loading' => false,
            'error' => null,
            'weather' => null,
            'weather_loading' => false,
            'hints' => [],
            'streams' => $running && ($withStreams || !empty($einsatz['streams_shared']))
                ? (new Stream())->getForEinsatz((int) $einsatz['id']) : [],
            'entries' => array_map(static function (array $entry): array {
                return ['number' => (int) $entry['zeilennummer'], 'time' => (string) $entry['zeitpunkt'], 'text' => (string) $entry['text']];
            }, array_slice((new Dokumentation())->getByEinsatzId($einsatz['id'], 'DESC'), 0, self::LOG_ENTRIES)),
        ];
        // After the operation nobody may follow the drones any more
        if (!$running || !$result['uavbos']) {
            $result['hints'] = FlightTimeService::getHints($einsatz);
            return $result;
        }
        if ($result['mission_linked'] && $withDrones) {
            $drones = self::getDrones($einsatz['uavbos_mission_id']);
            $result['drones'] = array_map([self::class, 'withAge'], $drones['value'] ?? []);
            $result['loading'] = $drones['loading'];
            $result['error'] = $drones['error'] !== null ? 'UAV-BOS antwortet gerade nicht.' : null;
        }
        if ($result['weather_station_id'] !== null) {
            $weather = self::loadWeather($result['weather_station_id']);
            $result['weather'] = $weather['value'];
            $result['weather_loading'] = $weather['loading'];
        }
        // At the end: UAV-BOS can take half a minute, an alarm must not be that old
        $result['hints'] = FlightTimeService::getHints($einsatz);
        return $result;
    }

    /**
     * @return array{value: mixed, error: string|null, loading: bool}
     */
    private static function getDrones(string $missionId): array {
        // Names and IDs only, so an old list does no harm if UAV-BOS fails for a moment
        $devices = self::remember('devices:' . $missionId, self::DEVICES_TTL, static function () use ($missionId): array {
            return array_map(static function (array $device): array {
                return [
                    'id' => (string) ($device['device']['id'] ?? ''),
                    'name' => trim((string) (($device['name'] ?? null) ?: ($device['device']['name'] ?? null) ?: 'Drohne')),
                ];
            }, UavBosApiService::getMissionDrones($missionId));
        }, true);
        if ($devices['value'] === null) {
            return $devices;
        }
        return self::remember('drones:' . $missionId, self::TELEMETRY_TTL, static function () use ($devices): array {
            return self::loadTelemetry($devices['value']);
        });
    }

    /**
     * @param array<int, array{id: string, name: string}> $devices
     * @return array<int, array<string, mixed>>
     */
    private static function loadTelemetry(array $devices): array {
        $started = microtime(true);
        $failure = null;
        $answers = 0;
        $drones = [];
        foreach ($devices as $device) {
            $sample = null;
            // Guest drones have no device record, so UAV-BOS gives no telemetry for them
            if ($device['id'] !== '' && microtime(true) - $started < self::DRONES_BUDGET) {
                try {
                    $sample = UavBosApiService::getLatestTelemetry($device['id']);
                    $answers++;
                } catch (\RuntimeException $e) {
                    // One failing drone must not hide the others
                    $failure = $e;
                }
            }
            // Without GPS a drone reports the position 0, 0
            $located = !empty($sample['position']['latitude']) && !empty($sample['position']['longitude']);
            $drones[] = [
                'id' => $device['id'],
                'name' => $device['name'],
                'latitude' => $located ? self::number($sample['position']['latitude']) : null,
                'longitude' => $located ? self::number($sample['position']['longitude']) : null,
                'height_m' => self::number(UavBosApiService::getHeight($sample ?: null), 1),
                'home_distance_m' => $located ? self::number($sample['position']['home_distance_m'] ?? null, 0) : null,
                'battery_percent' => self::number($sample['battery']['capacity_percent'] ?? null, 0),
                'remaining_seconds' => self::number($sample['battery']['remaining_flight_time_s'] ?? null, 0),
                'recorded_at' => $sample['recorded_at'] ?? null,
            ];
        }
        if ($failure !== null && $answers === 0) {
            throw $failure;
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
     * Current weather of a station or null. Waits if another request is just loading it.
     *
     * @return array<string, mixed>|null
     */
    public static function getWeather(string $stationId): ?array {
        UavBosApiService::setTimeout(self::REQUEST_TIMEOUT);
        for ($attempt = 0; $attempt < 24; $attempt++) {
            $weather = self::loadWeather($stationId);
            if (!$weather['loading']) {
                return $weather['value'];
            }
            usleep(500000);
        }
        return null;
    }

    /**
     * @return array{value: array<string, mixed>|null, error: string|null, loading: bool}
     */
    private static function loadWeather(string $stationId): array {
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
            return ['value' => null] + $cached;
        }
        $time = strtotime((string) $cached['value']['observed_at']);
        $cached['value']['age_seconds'] = $time !== false ? max(0, time() - $time) : null;
        $cached['value']['stale'] = $time === false || $cached['value']['age_seconds'] > self::WEATHER_MAX_AGE;
        return $cached;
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
     * Cached answer. Only one request at a time loads a new one, the others get the old value
     * or, if there is none yet, "loading".
     *
     * @param bool $keepOld Use the last good value if loading fails
     * @return array{value: mixed, error: string|null, loading: bool}
     */
    private static function remember(string $key, int $ttl, callable $load, bool $keepOld = false): array {
        $db = Database::getInstance()->getConnection();
        $now = time();
        $read = static function () use ($db, $key): ?array {
            $stmt = $db->prepare('SELECT value, fetched_at FROM uavbos_cache WHERE cache_key = ?');
            $stmt->execute([$key]);
            return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        };
        $decode = static function (?array $row): array {
            $entry = json_decode((string) ($row['value'] ?? ''), true);
            return is_array($entry) ? ['value' => $entry['value'] ?? null, 'error' => $entry['error'] ?? null, 'loading' => false]
                : ['value' => null, 'error' => null, 'loading' => true];
        };
        $row = $read();
        if ($row !== null && (int) $row['fetched_at'] > $now - $ttl) {
            return $decode($row);
        }

        $db->prepare('INSERT OR IGNORE INTO uavbos_cache (cache_key, value, fetched_at) VALUES (?, NULL, 0)')->execute([$key]);
        // Whoever changes the row has the job to load the new value
        $claim = $db->prepare('UPDATE uavbos_cache SET fetched_at = ? WHERE cache_key = ? AND fetched_at <= ?');
        $claim->execute([$now, $key, $now - $ttl]);
        if ($claim->rowCount() !== 1) {
            return $decode($read());
        }

        $failed = false;
        try {
            $entry = ['value' => $load(), 'error' => null];
        } catch (\RuntimeException $e) {
            $failed = true;
            error_log('UAV-BOS live: ' . $e->getMessage());
            $old = $keepOld ? $decode($row)['value'] : null;
            // Without $keepOld no old value: old positions would look current
            $entry = ['value' => $old, 'error' => $old === null ? $e->getMessage() : null];
        }
        // A short failure must not hide the data for the whole time
        $db->prepare('UPDATE uavbos_cache SET value = ?, fetched_at = ? WHERE cache_key = ?')
            ->execute([json_encode($entry), $failed ? time() - $ttl + self::ERROR_TTL : time(), $key]);
        $db->prepare('DELETE FROM uavbos_cache WHERE fetched_at < ?')->execute([$now - 86400]);
        return $entry + ['loading' => false];
    }

    private static function number($value, int $decimals = 6): ?float {
        return is_numeric($value) ? round((float) $value, $decimals) : null;
    }
}
