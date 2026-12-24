<?php
namespace App\Services;

use App\Models\Dokumentation;
use App\Models\Drohne;
use App\Models\Einsatz;
use App\Utils\Database;
use PDO;

/**
 * Interface for "Drohnen Flugzeit Kalkulation", the program that calculates when a drone has to turn round.
 * It reports all flying drones every 10 seconds. Everything it reports ends by itself, and if the reports
 * stop during a flight, that is said, too: silence must not look like all is well.
 */
class FlightTimeService {
    private const LEVELS = ['alarm', 'warning', 'normal', 'grey'];
    private const SILENCE_SHOWN = 900; // seconds
    private const MAX_DRONES = 50;

    public static function isEnabled(): bool {
        return self::tokenHash() !== '';
    }

    private static function tokenHash(): string {
        $configPath = dirname(__DIR__, 2) . '/config/config.php';
        $config = is_file($configPath) ? include $configPath : [];
        return (string)($config['flight_time_token_hash'] ?? '');
    }

    public static function createToken(): string {
        return 'flugzeit_' . bin2hex(random_bytes(24));
    }

    public static function hashToken(string $token): string {
        return hash('sha256', $token);
    }

    public static function isValidToken(string $token): bool {
        return $token !== '' && self::isEnabled() && hash_equals(self::tokenHash(), self::hashToken($token));
    }

    /**
     * Replaces what is known about all flying drones.
     *
     * @param array<int, mixed> $drones [{ device_id, name, level, title, text }]
     */
    public static function saveStates(array $drones, int $validSeconds): void {
        $db = Database::getInstance()->getConnection();
        $validUntil = time() + max(10, min(300, $validSeconds));
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->exec('DELETE FROM flight_time_state');
            $insert = $db->prepare('INSERT OR REPLACE INTO flight_time_state (device_id, name, level, title, text, valid_until) VALUES (?, ?, ?, ?, ?, ?)');
            foreach (array_slice($drones, 0, self::MAX_DRONES) as $drone) {
                $deviceId = self::text($drone['device_id'] ?? '', 64);
                $level = $drone['level'] ?? '';
                if ($deviceId !== '' && in_array($level, self::LEVELS, true)) {
                    $insert->execute([$deviceId, self::text($drone['name'] ?? '', 60) ?: 'Drohne', $level, self::text($drone['title'] ?? '', 100), self::text($drone['text'] ?? '', 100), $validUntil]);
                }
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** @param mixed $value */
    private static function text($value, int $length): string {
        return is_scalar($value) ? mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)$value)), 0, $length) : '';
    }

    /**
     * What the crew of this operation has to know.
     *
     * @param array<string, mixed> $einsatz
     * @return array<int, array{name: string, level: string, title: string, text: string}>
     */
    public static function getHints(array $einsatz): array {
        if (!empty($einsatz['endzeit']) || !self::isEnabled()) {
            return [];
        }
        $now = time();
        $stmt = Database::getInstance()->getConnection()->prepare('SELECT * FROM flight_time_state WHERE valid_until > ? ORDER BY name');
        $stmt->execute([$now - self::SILENCE_SHOWN]);
        $running = null;
        $hints = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $state) {
            $silent = (int)$state['valid_until'] < $now;
            if (!$silent && !in_array($state['level'], ['alarm', 'warning'], true)) {
                continue;
            }
            $running = $running ?? self::getRunning();
            $own = self::findOperation($state['device_id'], $state['name'], $running);
            // One that belongs to no operation is shown in all, it must not get lost
            if ($own !== null && (int)$own['id'] !== (int)$einsatz['id']) {
                continue;
            }
            $alarm = $state['level'] === 'alarm';
            $hints[] = $silent ? [
                'name' => $state['name'], 'level' => $alarm ? 'alarm' : 'grey',
                'title' => $alarm ? 'Zuletzt: ' . $state['title'] : 'Flugzeit-Kalkulation meldet sich nicht mehr',
                'text' => 'Es gelten Controller und Umkehrkarte',
            ] : ['name' => $state['name'], 'level' => $state['level'], 'title' => $state['title'], 'text' => $state['text']];
        }
        // Alarms first
        $order = array_flip(self::LEVELS);
        usort($hints, static function (array $a, array $b) use ($order): int {
            return [$order[$a['level']], $a['name']] <=> [$order[$b['level']], $b['name']];
        });
        return $hints;
    }

    /** @return array<int, array<string, mixed>> running operations with "air" = flights that are entered as started and not as landed */
    private static function getRunning(): array {
        $operations = Database::getInstance()->getConnection()->query("SELECT * FROM einsatz WHERE endzeit IS NULL OR endzeit = '' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($operations as &$operation) {
            $operation['air'] = self::getFlightsFromLog((int)$operation['id']);
        }
        return $operations;
    }

    /**
     * The entries for take-off and landing are written by the page of the operation, always in the same form.
     *
     * @return array<string, array{battery: string, started_at: string}> name of the drone => flight
     */
    private static function getFlightsFromLog(int $einsatzId): array {
        $air = [];
        foreach ((new Dokumentation())->getByEinsatzId($einsatzId, 'ASC') as $entry) {
            if (!preg_match('/^(.+?) mit Pilot .*? und Co-Pilot .*? ist mit Akku (.*) (gestartet|gelandet)\./su', (string)$entry['text'], $match)) {
                continue;
            }
            if ($match[3] === 'gestartet') {
                $air[$match[1]] = ['battery' => trim($match[2]), 'started_at' => (string)$entry['zeitpunkt']];
            } else {
                unset($air[$match[1]]);
            }
        }
        return $air;
    }

    /**
     * Name in the log for a drone of UAV-BOS or null
     *
     * @param array<string, mixed> $operation from getRunning()
     */
    private static function findInLog(string $deviceId, string $name, array $operation): ?string {
        static $assigned = null;
        if ($assigned === null) {
            $assigned = array_column((new Drohne())->getAllOrdered(), 'uavbos_device_id', 'name');
        }
        foreach (array_keys($operation['air']) as $entered) {
            $entered = (string)$entered;
            $device = (string)($assigned[$entered] ?? '');
            if ($device !== '' ? strcasecmp($device, $deviceId) === 0 : mb_strtolower($entered) === mb_strtolower($name)) {
                return $entered;
            }
        }
        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $running
     * @return array<string, mixed>|null
     */
    private static function findOperation(string $deviceId, string $name, array $running): ?array {
        foreach ($running as $operation) {
            if (self::findInLog($deviceId, $name, $operation) !== null) {
                return $operation;
            }
        }
        foreach ($running as $operation) {
            if (in_array(strtolower($deviceId), self::getMissionDevices((string)($operation['uavbos_mission_id'] ?? '')), true)) {
                return $operation;
            }
        }
        return count($running) === 1 ? $running[0] : null;
    }

    /** @return string[] drones of the mission as last loaded for the live situation, without a new request */
    private static function getMissionDevices(string $missionId): array {
        if ($missionId === '') {
            return [];
        }
        $stmt = Database::getInstance()->getConnection()->prepare('SELECT value FROM uavbos_cache WHERE cache_key = ?');
        $stmt->execute(['devices:' . $missionId]);
        $devices = json_decode((string)$stmt->fetchColumn(), true);
        return is_array($devices) ? array_map('strtolower', array_filter(array_map('strval', array_column($devices, 'id')))) : [];
    }

    /**
     * Flights of the running operations with the battery entered at the take-off
     *
     * @return array<int, array{device_id: string, battery: string|null, started_at: string}>
     */
    public static function getFlights(): array {
        $states = Database::getInstance()->getConnection()->query('SELECT device_id, name FROM flight_time_state')->fetchAll(PDO::FETCH_KEY_PAIR);
        $running = self::getRunning();
        $flights = [];
        $open = []; // entered flights that belong to no reported drone yet
        foreach ($running as $operation) {
            foreach ($operation['air'] as $entered => $flight) {
                $open[$operation['id'] . '|' . $entered] = $flight;
            }
        }
        foreach ($states as $deviceId => $name) {
            foreach ($running as $operation) {
                $entered = self::findInLog((string)$deviceId, (string)$name, $operation);
                if ($entered !== null) {
                    $flights[(string)$deviceId] = $operation['air'][$entered];
                    unset($open[$operation['id'] . '|' . $entered]);
                    break;
                }
            }
        }
        // Other names in both programs: clear only if one flight is entered and one drone is in the air
        $unknown = array_diff(array_map('strval', array_keys($states)), array_map('strval', array_keys($flights)));
        if (count($open) === 1 && count($unknown) === 1) {
            $flights[reset($unknown)] = reset($open);
        }
        $result = [];
        foreach ($flights as $deviceId => $flight) {
            $result[] = ['device_id' => (string)$deviceId, 'battery' => $flight['battery'] !== '' ? $flight['battery'] : null, 'started_at' => date('c', (int)strtotime($flight['started_at']))];
        }
        return $result;
    }

    /**
     * Writes into the log of the operation to which the drone belongs.
     *
     * @param string $key the same key is only entered once
     * @return bool false if there is no such operation
     */
    public static function addEntry(string $deviceId, string $text, string $key): bool {
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare('SELECT name FROM flight_time_state WHERE device_id = ?');
        $stmt->execute([$deviceId]);
        $operation = self::findOperation($deviceId, (string)$stmt->fetchColumn(), self::getRunning());
        if ($operation === null) {
            return false;
        }
        $db->prepare('DELETE FROM flight_time_entry WHERE created_at < ?')->execute([time() - 7 * 86400]);
        $stmt = $db->prepare('INSERT OR IGNORE INTO flight_time_entry (entry_key, created_at) VALUES (?, ?)');
        $stmt->execute([hash('sha256', $key), time()]);
        if ($stmt->rowCount() === 1) {
            (new Dokumentation())->addEntry((int)$operation['id'], self::text($text, 300));
        }
        return true;
    }
}
