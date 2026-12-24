<?php
namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Models\Einsatz;
use App\Services\FlightTimeService;

/**
 * Interface for "Drohnen Flugzeit Kalkulation". All requests except "hints" need its token in the header X-API-Key,
 * a login does not count. That is why they need no CSRF token.
 */
class FlugzeitController extends BaseController {
    /**
     * GET /api/v1/flugzeit/flights: entered flights with their battery
     */
    public function flights(): void {
        $this->requireToken('GET');
        $this->success(['flights' => FlightTimeService::getFlights()]);
    }

    /**
     * PUT /api/v1/flugzeit/drones: { drones: [{ device_id, name, level, title, text }], unseen, valid_seconds }
     * Always all drones that fly. An empty list: none is in the air, or with unseen: nobody knows.
     */
    public function drones(): void {
        $this->requireToken('PUT');
        $data = $this->getRequestData();
        if (!is_array($data) || !is_array($data['drones'] ?? null)) {
            $this->error('drones fehlt', 'VALIDATION_ERROR', 422);
        }
        FlightTimeService::saveStates(array_filter($data['drones'], 'is_array'), !empty($data['unseen']), (int)($data['valid_seconds'] ?? 60));
        $this->success();
    }

    /**
     * POST /api/v1/flugzeit/entries: { device_id, text, key }
     */
    public function entries(): void {
        $this->requireToken('POST');
        $data = $this->getRequestData();
        foreach (['device_id', 'text', 'key'] as $name) {
            if (!is_array($data) || !is_string($data[$name] ?? null) || trim($data[$name]) === '') {
                $this->error("{$name} fehlt", 'VALIDATION_ERROR', 422);
            }
        }
        $this->success(['entered' => FlightTimeService::addEntry($data['device_id'], $data['text'], $data['key'])]);
    }

    /**
     * GET /api/v1/flugzeit/hints?einsatz_id=1 for the page of the operation, with login
     */
    public function hints(): void {
        AuthMiddleware::handle();
        session_write_close();
        header('Cache-Control: no-store');
        $einsatz = (new Einsatz())->find((int)($_GET['einsatz_id'] ?? 0));
        if (!$einsatz) {
            $this->error('Diesen Einsatz gibt es nicht mehr.', 'NOT_FOUND', 404);
        }
        $this->success(['hints' => FlightTimeService::getHints($einsatz)]);
    }

    private function requireToken(string $method): void {
        header('Cache-Control: no-store');
        if (!FlightTimeService::isValidToken((string)($_SERVER['HTTP_X_API_KEY'] ?? ''))) {
            $this->error('Das Token stimmt nicht.', 'UNAUTHORIZED', 401);
        }
        if ($this->getMethod() !== $method) {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }
    }
}
