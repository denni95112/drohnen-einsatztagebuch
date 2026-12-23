<?php
namespace App\Controllers;

use App\Models\Dokumentation;
use App\Models\Einsatz;
use App\Utils\Validator;
use App\Middleware\AuthMiddleware;

/**
 * Documentation controller
 */
class DokumentationController extends BaseController {
    /**
     * Get documentation entries for operation
     */
    public function getByEinsatz($einsatzId) {
        // Read-only view: a valid token replaces the login, but only while the operation is running
        if (!\App\Services\ReadTokenService::isValid($einsatzId, $_GET['token'] ?? null)) {
            AuthMiddleware::handle();
        } else {
            $einsatz = (new Einsatz())->find((int) $einsatzId);
            if (!$einsatz) {
                $this->error('Diesen Einsatz gibt es nicht mehr.', 'NOT_FOUND', 404);
            }
            if (!empty($einsatz['endzeit'])) {
                $this->error('Der Einsatz ist abgeschlossen. Mitlesen geht nur während des Einsatzes.', 'OPERATION_COMPLETED', 410);
            }
            header('Cache-Control: no-store');
        }
        
        $model = new Dokumentation();
        $entries = $model->getByEinsatzId($einsatzId, 'DESC');
        
        $this->success($entries);
    }
    
    /**
     * Add documentation entry
     */
    public function create() {
        AuthMiddleware::handle();
        
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }
        
        $data = $this->getRequestData();
        $einsatzId = $data['einsatz_id'] ?? null;
        $text = isset($data['text']) ? (string) $data['text'] : '';
        
        if (!$einsatzId) {
            $this->error('einsatz_id is required', 'VALIDATION_ERROR', 400);
        }
        
        if (trim($text) === '') {
            $this->error('Text cannot be empty', 'VALIDATION_ERROR', 400);
        }
        
        $einsatz = (new Einsatz())->find($einsatzId);
        if (!$einsatz) {
            $this->error('Einsatz nicht gefunden.', 'NOT_FOUND', 404);
        }
        if (!empty($einsatz['endzeit'])) {
            $this->error('Der Einsatz ist abgeschlossen. Der Eintrag wurde nicht gespeichert.', 'OPERATION_COMPLETED', 409);
        }
        
        $text = Validator::sanitizeString($text);
        
        $model = new Dokumentation();
        $entry = $model->addEntry($einsatzId, $text);
        
        $this->created($entry, 'Documentation entry added successfully');
    }
}
