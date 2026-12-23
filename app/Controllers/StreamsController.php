<?php
namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Models\Einsatz;
use App\Models\Stream;

/**
 * Live streams of one operation. Fixed links are managed in the settings.
 */
class StreamsController extends BaseController {
    /**
     * GET /api/v1/streams/{einsatzId}
     */
    public function show($einsatzId): void {
        AuthMiddleware::handle();
        $einsatz = (new Einsatz())->find((int)$einsatzId);
        if (!$einsatz) {
            $this->error('Einsatz nicht gefunden.', 'NOT_FOUND', 404);
        }
        $this->sendState($einsatz);
    }
    
    /**
     * POST /api/v1/streams/{einsatzId}/add {name, url}
     */
    public function add($einsatzId): void {
        $einsatz = $this->requireRunning($einsatzId);
        $data = $this->getRequestData();
        $error = (new Stream())->add((int)$einsatzId, (string)($data['name'] ?? ''), (string)($data['url'] ?? ''));
        if ($error !== null) {
            $this->error($error, 'VALIDATION_ERROR', 422);
        }
        $this->sendState($einsatz);
    }
    
    /**
     * POST /api/v1/streams/{einsatzId}/remove {id}
     */
    public function remove($einsatzId): void {
        $einsatz = $this->requireRunning($einsatzId);
        $id = (int)($this->getRequestData()['id'] ?? 0);
        $stream = (new Stream())->find($id);
        // Fixed links belong to all operations, only an admin removes them
        if ($stream && (int)$stream['einsatz_id'] === (int)$einsatzId) {
            (new Stream())->delete($id);
        }
        $this->sendState($einsatz);
    }
    
    /**
     * POST /api/v1/streams/{einsatzId}/share {shared}: also show the streams to viewers of the monitor link
     */
    public function share($einsatzId): void {
        $this->requireRunning($einsatzId);
        (new Einsatz())->update((int)$einsatzId, ['streams_shared' => empty($this->getRequestData()['shared']) ? 0 : 1]);
        $this->sendState((new Einsatz())->find((int)$einsatzId));
    }
    
    private function sendState(array $einsatz): void {
        $this->success(['streams' => (new Stream())->getForEinsatz((int)$einsatz['id']), 'shared' => !empty($einsatz['streams_shared'])]);
    }
    
    private function requireRunning($einsatzId): array {
        AuthMiddleware::handle();
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }
        $einsatz = (new Einsatz())->find((int)$einsatzId);
        if (!$einsatz) {
            $this->error('Einsatz nicht gefunden.', 'NOT_FOUND', 404);
        }
        if (!empty($einsatz['endzeit'])) {
            $this->error('Der Einsatz ist abgeschlossen.', 'OPERATION_COMPLETED', 409);
        }
        return $einsatz;
    }
}
