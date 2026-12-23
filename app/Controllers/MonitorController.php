<?php
namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Models\Einsatz;
use App\Services\MonitorService;

/**
 * Settings of the situation monitor of one operation.
 */
class MonitorController extends BaseController {
    /**
     * GET /api/v1/monitor/{einsatzId}
     */
    public function show($einsatzId): void {
        AuthMiddleware::handle();
        $einsatz = (new Einsatz())->find((int) $einsatzId);
        if (!$einsatz) {
            $this->error('Einsatz nicht gefunden.', 'NOT_FOUND', 404);
        }
        $this->sendState($einsatz);
    }

    /**
     * POST /api/v1/monitor/{einsatzId}/save {key, on}: one element, so that two devices do not overwrite each other
     */
    public function save($einsatzId): void {
        AuthMiddleware::handle();
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }
        $data = $this->getRequestData();
        $db = \App\Utils\Database::getInstance()->getConnection();
        $db->exec('BEGIN IMMEDIATE');
        $einsatz = (new Einsatz())->find((int) $einsatzId);
        $keys = $einsatz ? array_column(MonitorService::getItems($einsatz), 'key') : [];
        $key = (string) ($data['key'] ?? '');
        if (!$einsatz || !empty($einsatz['endzeit']) || !in_array($key, $keys, true)) {
            $db->exec('ROLLBACK');
            if ($einsatz && empty($einsatz['endzeit'])) {
                $this->error('Diesen Stream gibt es nicht mehr.', 'VALIDATION_ERROR', 422);
            }
            $this->error('Der Einsatz ist abgeschlossen.', 'OPERATION_COMPLETED', 409);
        }
        $chosen = json_decode((string) $einsatz['monitor_items'], true);
        $chosen = array_intersect_key(is_array($chosen) ? $chosen : [], array_flip($keys));
        $chosen[$key] = !empty($data['on']);
        (new Einsatz())->update((int) $einsatzId, ['monitor_items' => json_encode($chosen)]);
        $db->exec('COMMIT');
        $this->sendState((new Einsatz())->find((int) $einsatzId));
    }

    private function sendState(array $einsatz): void {
        $this->success(['items' => MonitorService::getItems($einsatz), 'shared' => !empty($einsatz['streams_shared'])]);
    }
}
