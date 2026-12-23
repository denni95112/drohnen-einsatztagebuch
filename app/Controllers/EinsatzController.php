<?php
namespace App\Controllers;

use App\Models\Einsatz;
use App\Models\Personal;
use App\Services\DashboardApiService;
use App\Services\PDFService;
use App\Services\UavBosApiException;
use App\Services\UavBosApiService;
use App\Utils\Validator;
use App\Middleware\AuthMiddleware;

/**
 * Einsatz (Operation) controller
 */
class EinsatzController extends BaseController {
    /**
     * List all operations
     */
    public function index() {
        AuthMiddleware::handle(true); // Require admin
        
        $model = new Einsatz();
        $einsaetze = $model->getAllWithPersonal();
        
        $this->success($einsaetze);
    }
    
    /**
     * Get operation details
     */
    public function show($id) {
        AuthMiddleware::handle();
        
        $model = new Einsatz();
        $einsatz = $model->getWithPersonal($id);
        
        if (!$einsatz) {
            $this->error('Operation not found', 'NOT_FOUND', 404);
        }
        
        $einsatz['personal'] = $model->getPersonnel($id);
        
        $this->success($einsatz);
    }
    
    /**
     * Create new operation
     */
    public function create() {
        AuthMiddleware::handle();
        
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }

        if (DashboardApiService::isApiEnabled()) {
            DashboardApiService::syncPilotsToLocalPersonal(new Personal());
        }
        
        $data = $this->getRequestData();
        
        // Validation
        $errors = Validator::required($data, ['adresse', 'einsatzart', 'gruppenfuehrer_id', 'dokumentierende_id']);
        
        if (!empty($errors)) {
            $this->error('Validation failed', 'VALIDATION_ERROR', 422, $errors);
        }
        
        if (!Validator::integer($data['gruppenfuehrer_id'], 1) || !Validator::integer($data['dokumentierende_id'], 1)) {
            $this->error('Invalid personnel IDs', 'VALIDATION_ERROR', 422);
        }
        
        if (isset($data['gps_lat']) && !Validator::gpsLatitude($data['gps_lat'])) {
            $this->error('Invalid GPS latitude', 'VALIDATION_ERROR', 422);
        }
        
        if (isset($data['gps_lng']) && !Validator::gpsLongitude($data['gps_lng'])) {
            $this->error('Invalid GPS longitude', 'VALIDATION_ERROR', 422);
        }
        
        $model = new Einsatz();
        
        $einsatzData = [
            'einsatznummer' => $data['einsatznummer'] ?? date('Ymd'),
            'adresse' => Validator::sanitizeString($data['adresse']),
            'gps_lat' => $data['gps_lat'] ?? '',
            'gps_lng' => $data['gps_lng'] ?? '',
            'einsatzart' => Validator::sanitizeString($data['einsatzart']),
            'gruppenfuehrer_id' => (int)$data['gruppenfuehrer_id'],
            'dokumentierende_id' => (int)$data['dokumentierende_id'],
            'startzeit' => date('Y-m-d H:i:s')
        ];
        
        $einsatzId = $model->create($einsatzData);
        
        // Add personnel if provided
        if (!empty($data['personal']) && is_array($data['personal'])) {
            $model->addPersonnel($einsatzId, $data['personal']);
        }
        
        $this->created(['id' => $einsatzId], 'Operation created successfully');
    }
    
    /**
     * Update operation
     */
    public function update($id) {
        AuthMiddleware::handle();
        
        if ($this->getMethod() !== 'PUT' && $this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }
        
        $model = new Einsatz();
        $einsatz = $model->find($id);
        
        if (!$einsatz) {
            $this->error('Operation not found', 'NOT_FOUND', 404);
        }
        
        $data = $this->getRequestData();
        
        // Only the operation number may still change after completion
        if (!empty($einsatz['endzeit']) && (isset($data['adresse']) || isset($data['personal']))) {
            $this->error('Der Einsatz ist abgeschlossen.', 'OPERATION_COMPLETED', 409);
        }
        
        $updateData = [];
        if (isset($data['einsatznummer'])) {
            $updateData['einsatznummer'] = Validator::sanitizeString($data['einsatznummer']);
        }
        if (isset($data['adresse'])) {
            $updateData['adresse'] = Validator::sanitizeString($data['adresse']);
        }
        
        if (!empty($updateData)) {
            $model->update($id, $updateData);
        }
        
        // Update personnel if provided
        if (isset($data['personal']) && is_array($data['personal'])) {
            $model->updatePersonnel($id, $data['personal']);
        }
        
        $this->success(['id' => $id], 'Operation updated successfully');
    }
    
    /**
     * Complete operation
     */
    public function complete($id) {
        AuthMiddleware::handle();
        
        if ($this->getMethod() !== 'POST') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }
        
        $model = new Einsatz();
        $einsatz = $model->find($id);
        
        if (!$einsatz) {
            $this->error('Operation not found', 'NOT_FOUND', 404);
        }
        
        $model->complete($id);
        
        $this->success(['id' => $id, 'mission' => $this->completeMission($model, (int) $id)], 'Operation completed successfully');
    }
    
    /**
     * End the linked UAV-BOS mission, too. The operation is already completed, whatever UAV-BOS answers.
     * Completing again repeats only this.
     *
     * @return string '' = nothing to do, 'closed', 'forbidden' or 'failed'
     */
    private function completeMission(Einsatz $model, int $id): string {
        $einsatz = $model->find($id);
        $missionId = (string) ($einsatz['uavbos_mission_id'] ?? '');
        // Another running operation may need the same mission
        if ($missionId === '' || !UavBosApiService::isEnabled() || $model->getRunningByMission($missionId)) {
            return '';
        }
        // A slow answer must not block other requests of this user
        session_write_close();
        UavBosApiService::setTimeout(8);
        try {
            UavBosApiService::completeMission($missionId, (string) $einsatz['endzeit']);
            return 'closed';
        } catch (\RuntimeException $e) {
            error_log('UAV-BOS: mission not ended: ' . $e->getMessage());
            return $e instanceof UavBosApiException && $e->getHttpStatus() === 403 ? 'forbidden' : 'failed';
        }
    }
    
    /**
     * Generate PDF
     */
    public function pdf($id) {
        AuthMiddleware::handle();
        
        if ($this->getMethod() !== 'GET') {
            $this->error('Method not allowed', 'METHOD_NOT_ALLOWED', 405);
        }
        
        try {
            $dompdf = PDFService::generateReport($id);
            $dompdf->stream("einsatzbericht_" . $id . ".pdf", ["Attachment" => true]);
            exit;
        } catch (\Throwable $e) {
            $this->error($e->getMessage(), 'PDF_GENERATION_ERROR', 500);
        }
    }
}
