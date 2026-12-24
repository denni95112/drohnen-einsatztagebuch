<?php
namespace App\Services;

use App\Models\Dokumentation;
use App\Models\Drohne;
use App\Models\Einsatz;
use App\Utils\Database;
use PDO;

/**
 * Interface for "Drohnen Flugzeit Kalkulation", the program that calculates when a drone has to turn round.
 * It reports all flying drones every 10 seconds, also that none is flying. Everything it reports ends by itself, and if the
 * reports stop during a flight, that is said, too: silence must not look like all is well.
 */
class FlightTimeService {
    private const LEVELS = ['alarm', 'warning', 'grey', 'normal'];
    private const MAX_DRONES = 50;
    private const LONGEST_FLIGHT = 5400; // seconds. A start without a landing that is older was forgotten
    private const SILENCE_SHOWN = 1800; // without a start in the log
    private const NOTICED_AFTER = 120; // so long a drone may be in the air until the program sees it
    private const PROGRAM = 'Flugzeit-Kalkulation';
    private const FALLBACK = 'Es gelten Controller und Umkehrkarte';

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
     * @param bool $unseen the program can not see whether a drone is flying
     */
    public static function saveStates(array $drones, bool $unseen, int $validSeconds): void {
        $db = Database::getInstance()->getConnection();
        $validUntil = time() + max(10, min(300, $validSeconds));
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->prepare('INSERT OR REPLACE INTO flight_time_report (id, valid_until, unseen) VALUES (1, ?, ?)')->execute([$validUntil, (int)$unseen]);
            // Without measured values the last ones stay: an alarm does not end because the program was started again
            if ($unseen) {
                $db->prepare('UPDATE flight_time_state SET reported_at = ? WHERE reported_at >= ?')->execute([$validUntil - 1, $validUntil]);
            } else {
                $db->exec('DELETE FROM flight_time_state');
            }
            $insert = $db->prepare('INSERT OR REPLACE INTO flight_time_state (device_id, name, level, title, text, reported_at) VALUES (?, ?, ?, ?, ?, ?)');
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
     * What the crew of this operation has to know. Hints for a drone appear in all running operations, with its name: whether
     * it belongs to this one is only a guess, and an alarm must not get lost.
     *
     * @param array<string, mixed> $einsatz
     * @return array<int, array{name: string, level: string, title: string, text: string}>
     */
    public static function getHints(array $einsatz): array {
        if (!empty($einsatz['endzeit']) || !self::isEnabled()) {
            return [];
        }
        $db = Database::getInstance()->getConnection();
        $now = time();
        $report = $db->query('SELECT valid_until, unseen FROM flight_time_report')->fetch(PDO::FETCH_ASSOC) ?: ['valid_until' => 0, 'unseen' => 0];
        $states = $db->query('SELECT * FROM flight_time_state')->fetchAll(PDO::FETCH_ASSOC);
        $flights = self::getFlightsFromLog((int)$einsatz['id']);
        $started = array_filter($flights, static function (array $flight) use ($now): bool {
            return $flight['landed_at'] === null && $now - $flight['started_at'] < self::LONGEST_FLIGHT;
        });
        $hints = [];
        $add = static function (string $name, string $level, string $title, string $text) use (&$hints): void {
            $hints[] = ['name' => $name, 'level' => $level, 'title' => $title, 'text' => $text];
        };
        $lastReport = (int)$report['valid_until'];
        $isReporting = $lastReport >= $now;
        $waiting = false;
        foreach ($states as $state) {
            // Every state holds the end of validity of the report in which it was
            if ($isReporting && (int)$state['reported_at'] === $lastReport) {
                if ($state['level'] !== 'normal') {
                    $add($state['name'], $state['level'], $state['title'], $state['text']);
                }
                continue;
            }
            if (self::isOver($state, $flights, $now)) {
                continue;
            }
            $waiting = true;
            if ($state['level'] === 'alarm') {
                $add($state['name'], 'alarm', 'Zuletzt: ' . $state['title'], self::FALLBACK);
            }
        }
        if (!$isReporting || $report['unseen']) {
            if ($waiting || $started !== []) {
                $add(self::PROGRAM, 'grey', $isReporting ? 'Zurzeit kommen keine Messwerte' : 'Es kommen keine Meldungen', self::FALLBACK);
            }
        } else {
            $reported = array_map('strtolower', array_column($states, 'device_id'));
            foreach ($started as $name => $flight) {
                $device = self::getAssignedDevice((string)$name);
                if ($device !== '' && !in_array($device, $reported, true) && $now - $flight['started_at'] > self::NOTICED_AFTER) {
                    $add((string)$name, 'grey', self::PROGRAM . ' sieht diese Drohne nicht', self::FALLBACK);
                }
            }
        }
        // Alarms first
        $order = array_flip(self::LEVELS);
        usort($hints, static function (array $a, array $b) use ($order): int {
            return [$order[$a['level']], $a['name']] <=> [$order[$b['level']], $b['name']];
        });
        return $hints;
    }

    /**
     * Can a drone that is no longer reported not be in the air any more?
     *
     * @param array<string, mixed> $state
     * @param array<string, array{battery: string, started_at: int, landed_at: int|null}> $flights
     */
    private static function isOver(array $state, array $flights, int $now): bool {
        $lastSeen = (int)$state['reported_at'] - 60;
        $entered = self::findInLog($state['device_id'], $state['name'], $flights);
        $flight = $entered === null ? null : $flights[$entered];
        if ($flight !== null && $flight['landed_at'] !== null && $flight['landed_at'] > $lastSeen) {
            return true;
        }
        // An older entry says nothing about the flight that was reported
        if ($flight === null || $flight['landed_at'] !== null || $lastSeen - $flight['started_at'] >= self::LONGEST_FLIGHT) {
            return $now - $lastSeen > self::SILENCE_SHOWN;
        }
        return $now - $flight['started_at'] >= self::LONGEST_FLIGHT;
    }

    /** @return array<int, array<string, mixed>> running operations, the newest first, with "air" = flights without a landing */
    private static function getRunning(): array {
        $operations = Database::getInstance()->getConnection()->query("SELECT * FROM einsatz WHERE endzeit IS NULL OR endzeit = '' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
        $now = time();
        foreach ($operations as &$operation) {
            $operation['air'] = array_filter(self::getFlightsFromLog((int)$operation['id']), static function (array $flight) use ($now): bool {
                return $flight['landed_at'] === null && $now - $flight['started_at'] < self::LONGEST_FLIGHT;
            });
        }
        return $operations;
    }

    /**
     * The last flight of every drone. The entries for take-off and landing are written by the page of the operation, always in
     * the same form.
     *
     * @return array<string, array{battery: string, started_at: int, landed_at: int|null}> name of the drone => flight
     */
    private static function getFlightsFromLog(int $einsatzId): array {
        $flights = [];
        foreach ((new Dokumentation())->getByEinsatzId($einsatzId, 'ASC') as $entry) {
            if (!preg_match('/^(.+?) mit Pilot .*? und Co-Pilot .*? ist mit Akku (.*) (gestartet|gelandet)\./su', (string)$entry['text'], $match)) {
                continue;
            }
            $time = (int)strtotime((string)$entry['zeitpunkt']);
            // In the night of the change to winter time an hour exists twice
            if ($time > time() + 60) {
                $time -= 3600;
            }
            if ($match[3] === 'gestartet') {
                $flights[$match[1]] = ['battery' => trim($match[2]), 'started_at' => $time, 'landed_at' => null];
            } elseif (isset($flights[$match[1]])) {
                $flights[$match[1]]['landed_at'] = $time;
            }
        }
        return $flights;
    }

    /** @return string device of UAV-BOS assigned in the settings, lower case, or '' */
    private static function getAssignedDevice(string $name): string {
        return self::getAssigned()[$name] ?? '';
    }

    /** @return array<string, string> name of the drone => device */
    private static function getAssigned(): array {
        static $assigned = null;
        if ($assigned === null) {
            $assigned = array_map('strtolower', array_filter(array_map('strval', array_column((new Drohne())->getAllOrdered(), 'uavbos_device_id', 'name'))));
        }
        return $assigned;
    }

    /**
     * Name in the log for a drone of UAV-BOS or null
     *
     * @param array<string, mixed> $flights name of the drone => anything
     */
    private static function findInLog(string $deviceId, string $name, array $flights): ?string {
        foreach (array_keys($flights) as $entered) {
            $entered = (string)$entered;
            $device = self::getAssignedDevice($entered);
            if ($device !== '' ? $device === strtolower($deviceId) : mb_strtolower($entered) === mb_strtolower($name)) {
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
            if (self::findInLog($deviceId, $name, $operation['air']) !== null) {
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
        return is_array($devices) ? array_map('strtolower', array_filter(array_map('strval', array_column($devices['value'] ?? [], 'id')))) : [];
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
                $entered = self::findInLog((string)$deviceId, (string)$name, $operation['air']);
                if ($entered !== null) {
                    $flights[(string)$deviceId] = $operation['air'][$entered];
                    unset($open[$operation['id'] . '|' . $entered]);
                    break;
                }
            }
        }
        // Other names in both programs: clear only if one flight is entered and one drone is in the air, both without an assignment
        $assigned = self::getAssigned();
        $open = array_filter($open, static function (string $key) use ($assigned): bool {
            return !isset($assigned[explode('|', $key, 2)[1]]);
        }, ARRAY_FILTER_USE_KEY);
        $unknown = array_filter(array_diff(array_map('strval', array_keys($states)), array_map('strval', array_keys($flights))), static function (string $device) use ($assigned): bool {
            return !in_array(strtolower($device), $assigned, true);
        });
        if (count($open) === 1 && count($unknown) === 1) {
            $flights[reset($unknown)] = reset($open);
        }
        $result = [];
        foreach ($flights as $deviceId => $flight) {
            $result[] = ['device_id' => (string)$deviceId, 'battery' => $flight['battery'] !== '' ? $flight['battery'] : null, 'started_at' => gmdate('c', $flight['started_at'])];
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
