<?php
namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Models\Dokumentation;
use App\Models\Einsatz;
use App\Services\LiveSituationService;
use App\Services\UavBosApiException;
use App\Services\UavBosApiService;
use App\Utils\Database;
use PDO;

/**
 * Endpoints for the optional UAV-BOS integration.
 */
class UavBosController extends BaseController {
    private function requireEnabled(): void {
        AuthMiddleware::handle();
        if (!UavBosApiService::isEnabled()) {
            $this->error('UAV-BOS-Integration ist nicht aktiviert.', 'NOT_FOUND', 404);
        }
        // Release the session lock. Otherwise a slow answer blocks all other requests of this user.
        session_write_close();
    }

    private function serviceError(\RuntimeException $e): void {
        error_log('UAV-BOS: ' . $e->getMessage());
        $this->error('UAV-BOS antwortet nicht wie erwartet: ' . $e->getMessage(), 'UAVBOS_ERROR', 502);
    }

    public function missions(): void {
        $this->requireEnabled();
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }
        try {
            $missions = UavBosApiService::getMissions();
        } catch (\RuntimeException $e) {
            $this->serviceError($e);
        }
        $linked = (new Einsatz())->getLinkedMissionIds();
        $this->success(array_map(static function (array $mission) use ($linked): array {
            return [
                'id' => (string) ($mission['id'] ?? ''),
                'label' => trim((string) ($mission['keyword'] ?? '')) ?: 'Unbenannte Mission',
                'number' => trim((string) ($mission['mission_number'] ?? '')),
                'address' => implode(', ', array_filter([
                    trim((string) ($mission['street'] ?? '')),
                    trim(($mission['postal_code'] ?? '') . ' ' . ($mission['city'] ?? ''))
                ])),
                // Without a street it is only a town, then the coordinates are more precise
                'has_street' => trim((string) ($mission['street'] ?? '')) !== '',
                'location_comment' => trim((string) ($mission['location_comment'] ?? '')),
                'latitude' => is_numeric($mission['latitude'] ?? null) ? (float) $mission['latitude'] : null,
                'longitude' => is_numeric($mission['longitude'] ?? null) ? (float) $mission['longitude'] : null,
                'started_at' => UavBosApiService::toLocalTime($mission['started_at'] ?? null),
                'active' => in_array($mission['status'] ?? null, ['active', 'paused'], true),
                'linked' => in_array(strtolower((string) ($mission['id'] ?? '')), $linked, true)
            ];
        }, $missions));
    }

    public function linkMission($einsatzId): void {
        $this->requireEnabled();
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }

        $einsatz = (new Einsatz())->find((int) $einsatzId);
        if (!$einsatz) {
            $this->error('Einsatz nicht gefunden.', 'NOT_FOUND', 404);
        }
        if (!empty($einsatz['endzeit'])) {
            $this->error('Einem abgeschlossenen Einsatz kann keine Mission zugeordnet werden.', 'EINSATZ_COMPLETED', 409);
        }

        $data = $this->getRequestData();
        $missionId = trim((string) ($data['mission_id'] ?? ''));
        if ($missionId !== '' && !self::isUuid($missionId)) {
            $this->error('Ungültige UAV-BOS-Missions-ID.', 'VALIDATION_ERROR', 422);
        }
        try {
            $exists = $missionId === '' || UavBosApiService::getMission($missionId) !== null;
        } catch (\RuntimeException $e) {
            $this->serviceError($e);
        }
        if (!$exists) {
            $this->error('Die Mission wurde in UAV-BOS nicht gefunden oder ist nicht freigegeben.', 'MISSION_NOT_FOUND', 404);
        }

        $einsatzModel = new Einsatz();
        $einsatzModel->update((int) $einsatzId, ['uavbos_mission_id' => $missionId !== '' ? $missionId : null]);
        $this->deleteHeightState((int) $einsatzId);
        $this->success(['mission_id' => $missionId !== '' ? $missionId : null], 'UAV-BOS-Mission gespeichert.');
    }

    public function pollHeights($einsatzId): void {
        $this->requireEnabled();
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }

        $einsatz = (new Einsatz())->find((int) $einsatzId);
        if (!$einsatz) {
            $this->error('Einsatz nicht gefunden.', 'NOT_FOUND', 404);
        }
        if (!empty($einsatz['endzeit']) || empty($einsatz['uavbos_mission_id'])) {
            $this->success(['entries' => []]);
        }

        // First ask the external service, which can take long. The database is locked only afterwards.
        $samples = [];
        try {
            foreach (UavBosApiService::getMissionDrones($einsatz['uavbos_mission_id']) as $missionDevice) {
                $deviceId = (string) ($missionDevice['device']['id'] ?? '');
                $sample = $deviceId !== '' ? UavBosApiService::getLatestTelemetry($deviceId) : null;
                if (is_numeric($sample['altitude']['height_m'] ?? null)) {
                    $samples[$deviceId] = [
                        'name' => trim((string) ($missionDevice['name'] ?? $missionDevice['device']['name'] ?? 'Drohne')),
                        'height' => (float) $sample['altitude']['height_m'],
                        'recorded_at' => (string) ($sample['recorded_at'] ?? '')
                    ];
                }
            }
        } catch (\RuntimeException $e) {
            $this->serviceError($e);
        }

        $newEntries = [];
        $heights = [];
        $db = Database::getInstance()->getConnection();
        // Several devices may show this operation. IMMEDIATE lets only one of them log a change.
        $db->exec('BEGIN IMMEDIATE');
        try {
            // Completed or linked to another mission while waiting for the answers?
            $current = (new Einsatz())->find((int) $einsatzId);
            if (!$current || !empty($current['endzeit']) || $current['uavbos_mission_id'] !== $einsatz['uavbos_mission_id']) {
                $samples = [];
            }
            foreach ($samples as $deviceId => $sample) {
                $deviceId = (string) $deviceId;
                $state = $this->getHeightState((int) $einsatzId, $deviceId);
                if (!$this->isFreshSample($sample['recorded_at'])) {
                    continue;
                }
                $heights[$deviceId] = round($sample['height'], 1);
                if ($state !== null && (abs($sample['height'] - (float) $state['last_height_m']) < 1.0
                    || strtotime($sample['recorded_at']) <= strtotime($state['last_recorded_at']))) {
                    continue;
                }
                $newEntries[] = (new Dokumentation())->addEntry(
                    (int) $einsatzId,
                    $sample['name'] . ': Flughöhe ' . number_format($sample['height'], 1, ',', '') . ' m',
                    $this->formatRecordedAt($sample['recorded_at'])
                );
                $this->saveHeightState((int) $einsatzId, $deviceId, $sample['height'], $sample['recorded_at']);
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }

        $this->success(['entries' => $newEntries, 'heights' => $heights]);
    }

    public function weatherStations(): void {
        $this->requireEnabled();
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }
        try {
            $stations = UavBosApiService::getWeatherStations();
        } catch (UavBosApiException $e) {
            if ($e->getHttpStatus() === 403) {
                $this->error('Dem API-Key fehlt das Recht weather:read.', 'WEATHER_FORBIDDEN', 403);
            }
            $this->serviceError($e);
        } catch (\RuntimeException $e) {
            $this->serviceError($e);
        }
        $this->success(array_map(static function (array $station): array {
            return [
                'id' => (string) ($station['id'] ?? ''),
                'name' => trim((string) ($station['name'] ?? '')) ?: 'Wetterstation',
                'last_reading_at' => $station['last_reading_at'] ?? null
            ];
        }, $stations));
    }

    /**
     * Settings of one operation, shared by all devices: weather_station_id (UUID or '')
     */
    public function saveSettings($einsatzId): void {
        $this->requireEnabled();
        $this->requireRunning($einsatzId);
        $data = $this->getRequestData();
        $changes = [];
        if (array_key_exists('weather_station_id', $data)) {
            $stationId = trim((string) $data['weather_station_id']);
            if ($stationId !== '' && !self::isUuid($stationId)) {
                $this->error('Ungültige Wetterstation.', 'VALIDATION_ERROR', 422);
            }
            $changes['weather_station_id'] = $stationId !== '' ? $stationId : null;
        }
        if ($changes === []) {
            $this->error('Keine Einstellung angegeben.', 'VALIDATION_ERROR', 422);
        }
        (new Einsatz())->update((int) $einsatzId, $changes);
        $this->success($changes, 'Einstellung gespeichert.');
    }

    /**
     * Write the current weather into the log. Several devices may ask at the same time,
     * so the same reading is logged only once.
     */
    public function logWeather($einsatzId): void {
        $this->requireEnabled();
        $einsatz = $this->requireRunning($einsatzId);
        if (empty($einsatz['weather_station_id'])) {
            $this->error('Für diesen Einsatz ist keine Wetterstation ausgewählt.', 'NO_STATION', 409);
        }
        $weather = LiveSituationService::getWeather($einsatz['weather_station_id']);
        if ($weather === null || !empty($weather['stale'])) {
            $this->success(['entry' => null, 'available' => false], 'Die Wetterstation liefert keine aktuellen Werte.');
        }

        $text = LiveSituationService::describeWeather($weather);
        $db = Database::getInstance()->getConnection();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $db->prepare('SELECT endzeit FROM einsatz WHERE id = ?');
            $stmt->execute([(int) $einsatzId]);
            $running = $stmt->fetchColumn() === null;
            // The same reading, or another one of the same station within a minute
            $prefix = substr($text, 0, (int) strpos($text, '):') + 2);
            $stmt = $db->prepare('SELECT COUNT(*) FROM einsatz_dokumentation WHERE einsatz_id = ?
                AND ((text = ? AND zeitpunkt >= ?) OR (substr(CAST(text AS BLOB), 1, ?) = CAST(? AS BLOB) AND zeitpunkt >= ?))');
            $stmt->execute([(int) $einsatzId, $text, date('Y-m-d H:i:s', time() - 600), strlen($prefix), $prefix, date('Y-m-d H:i:s', time() - 60)]);
            $entry = $running && (int) $stmt->fetchColumn() === 0
                ? (new Dokumentation())->addEntry((int) $einsatzId, $text) : null;
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
        $this->success(['entry' => $entry, 'available' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function requireRunning($einsatzId): array {
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }
        $einsatz = (new Einsatz())->find((int) $einsatzId);
        if (!$einsatz) {
            $this->error('Einsatz nicht gefunden.', 'NOT_FOUND', 404);
        }
        if (!empty($einsatz['endzeit'])) {
            $this->error('Der Einsatz ist abgeschlossen.', 'OPERATION_COMPLETED', 409);
        }
        return $einsatz;
    }

    public static function isUuid(string $value): bool {
        return preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $value) === 1;
    }

    private function deleteHeightState(int $einsatzId): void {
        $stmt = Database::getInstance()->getConnection()->prepare('DELETE FROM uavbos_height_state WHERE einsatz_id = ?');
        $stmt->execute([$einsatzId]);
    }

    private function getHeightState(int $einsatzId, string $deviceId): ?array {
        $stmt = Database::getInstance()->getConnection()->prepare(
            'SELECT last_height_m, last_recorded_at FROM uavbos_height_state WHERE einsatz_id = ? AND device_id = ?'
        );
        $stmt->execute([$einsatzId, $deviceId]);
        $state = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($state) ? $state : null;
    }

    private function saveHeightState(int $einsatzId, string $deviceId, float $height, string $recordedAt): void {
        $stmt = Database::getInstance()->getConnection()->prepare(
            'INSERT OR REPLACE INTO uavbos_height_state (einsatz_id, device_id, last_height_m, last_recorded_at)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$einsatzId, $deviceId, $height, $recordedAt]);
    }

    private function isFreshSample(string $recordedAt): bool {
        try {
            return time() - (new \DateTimeImmutable($recordedAt))->getTimestamp() <= 120;
        } catch (\Exception $e) {
            return false;
        }
    }

    private function formatRecordedAt(string $recordedAt): string {
        try {
            return (new \DateTimeImmutable($recordedAt))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                ->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            return date('Y-m-d H:i:s');
        }
    }
}
