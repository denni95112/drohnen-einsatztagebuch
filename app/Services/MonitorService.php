<?php
namespace App\Services;

use App\Models\Stream;

/**
 * Situation monitor: what it shows is chosen per operation, and it exists only while the operation is running.
 */
class MonitorService {
    /** More streams at once would be too small and need too much data, unless somebody wants them */
    private const DEFAULT_STREAMS = 4;

    /**
     * Elements that can be switched on and off
     *
     * @param array<string, mixed> $einsatz
     * @return array<int, array{key: string, name: string, on: bool}>
     */
    public static function getItems(array $einsatz): array {
        $chosen = json_decode((string) ($einsatz['monitor_items'] ?? ''), true);
        $chosen = is_array($chosen) ? $chosen : [];
        $items = [
            ['key' => 'map', 'name' => 'Karte und Drohnen', 'on' => true],
            ['key' => 'log', 'name' => 'Letzte Protokolleinträge', 'on' => true],
        ];
        foreach ((new Stream())->getForEinsatz((int) $einsatz['id']) as $index => $stream) {
            $items[] = ['key' => 'stream-' . $stream['id'], 'name' => $stream['name'], 'on' => $index < self::DEFAULT_STREAMS];
        }
        return array_map(static function (array $item) use ($chosen): array {
            $item['on'] = (bool) ($chosen[$item['key']] ?? $item['on']);
            return $item;
        }, $items);
    }

    /**
     * Leaves out what is switched off. The data itself is removed, viewers of the link could read it otherwise.
     *
     * @param array<string, mixed> $data Result of LiveSituationService::get
     * @param array<string, mixed> $einsatz
     * @return array<string, mixed>
     */
    public static function filter(array $data, array $einsatz): array {
        $on = array_column(self::getItems($einsatz), 'on', 'key');
        $data['shows'] = ['map' => $on['map'], 'log' => $on['log']];
        if (!$on['map']) {
            $data['drones'] = [];
            $data['operation']['latitude'] = $data['operation']['longitude'] = null;
        }
        if (!$on['log']) {
            $data['entries'] = [];
        }
        $data['streams'] = array_values(array_filter($data['streams'], static function (array $stream) use ($on): bool {
            return $on['stream-' . $stream['id']] ?? false;
        }));
        return $data;
    }

    /**
     * @return string Link for viewers without login, or '' if no token can be made
     */
    public static function getUrl(int $einsatzId): string {
        $token = ReadTokenService::getToken($einsatzId, ReadTokenService::MONITOR);
        return $token === '' ? '' : getBaseUrl() . '/public/index.php?page=lagemonitor&einsatz_id=' . $einsatzId . '&token=' . $token;
    }
}
