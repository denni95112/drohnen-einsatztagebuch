<?php
namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Models\Einsatz;
use App\Services\AuthService;
use App\Services\LiveSituationService;
use App\Services\MonitorService;
use App\Services\ReadTokenService;

/**
 * Live situation of an operation for the log page and the situation monitor.
 */
class LiveController extends BaseController {
    /**
     * GET /api/v1/live/{id}, with login or with the token of the monitor link.
     * ?monitor=1 (always with the token) gives only what the monitor shows, and only while the operation is running.
     * ?drones=0 leaves out the telemetry, if only settings and weather are needed.
     */
    public function show($einsatzId): void {
        $hasToken = ReadTokenService::isValid($einsatzId, $_GET['token'] ?? null, ReadTokenService::MONITOR);
        if (!$hasToken) {
            AuthMiddleware::handle();
        }
        $this->requireGet();
        $einsatz = (new Einsatz())->getWithPersonal((int) $einsatzId);
        if (!$einsatz) {
            $this->error('Diesen Einsatz gibt es nicht mehr.', 'NOT_FOUND', 404);
        }
        $forMonitor = $hasToken || !empty($_GET['monitor']);
        if ($forMonitor && !empty($einsatz['endzeit'])) {
            $this->error('Der Einsatz ist abgeschlossen. Den Lagemonitor gibt es nur während des Einsatzes.', 'OPERATION_COMPLETED', 410);
        }
        $loggedIn = AuthService::isAuthenticated();
        // Release the session lock, a slow answer of UAV-BOS must not block other requests
        session_write_close();
        header('Cache-Control: no-store');
        $data = LiveSituationService::get($einsatz, ($_GET['drones'] ?? '1') !== '0', $loggedIn);
        $this->success($forMonitor ? MonitorService::filter($data, $einsatz) : $data);
    }

    /**
     * GET /api/v1/live/current: the running operation, for a monitor that is always on
     */
    public function current(): void {
        AuthMiddleware::handle();
        $this->requireGet();
        header('Cache-Control: no-store');
        $einsatz = (new Einsatz())->getRunning();
        $this->success(['einsatz_id' => $einsatz ? (int) $einsatz['id'] : null]);
    }

    private function requireGet(): void {
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }
    }
}
