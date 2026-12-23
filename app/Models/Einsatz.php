<?php
namespace App\Models;

use App\Utils\Validator;
use PDO;

/**
 * Einsatz (Operation) model
 */
class Einsatz extends BaseModel {
    public const ARTEN = ['Personensuche', 'Brandeinsatz', 'Erkundung', 'Öl auf Gewässer', 'Ölspur', 'sonst. TH', 'Übung'];
    
    protected $table = 'einsatz';
    
    /**
     * Get all operations with personal info
     */
    public function getAllWithPersonal() {
        $sql = "SELECT e.*, 
                p1.vorname || ' ' || p1.nachname AS gruppenfuehrer,
                p2.vorname || ' ' || p2.nachname AS dokumentierende
                FROM einsatz e
                LEFT JOIN personal p1 ON e.gruppenfuehrer_id = p1.id
                LEFT JOIN personal p2 ON e.dokumentierende_id = p2.id
                ORDER BY e.id DESC";
        $stmt = $this->db->query($sql);
        return array_map([$this, 'decodeTexts'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
    
    private function decodeTexts(array $einsatz): array {
        foreach (['einsatznummer', 'adresse', 'einsatzart'] as $field) {
            $einsatz[$field] = Validator::decodeStoredText($einsatz[$field]);
        }
        return $einsatz;
    }
    
    /**
     * Get operation with personal info
     */
    public function getWithPersonal($id) {
        $stmt = $this->db->prepare("SELECT e.*, 
                p1.vorname || ' ' || p1.nachname AS gruppenfuehrer,
                p2.vorname || ' ' || p2.nachname AS dokumentierende
                FROM einsatz e
                LEFT JOIN personal p1 ON e.gruppenfuehrer_id = p1.id
                LEFT JOIN personal p2 ON e.dokumentierende_id = p2.id
                WHERE e.id = ?");
        $stmt->execute([$id]);
        $einsatz = $stmt->fetch(PDO::FETCH_ASSOC);
        return $einsatz ? $this->decodeTexts($einsatz) : false;
    }
    
    /**
     * Get personnel for operation
     */
    public function getPersonnel($einsatzId) {
        $stmt = $this->db->prepare("SELECT p.* FROM personal p 
                INNER JOIN einsatz_personal ep ON p.id = ep.personal_id 
                WHERE ep.einsatz_id = ?");
        $stmt->execute([$einsatzId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    /**
     * Add personnel to operation
     */
    public function addPersonnel($einsatzId, $personalIds) {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("INSERT INTO einsatz_personal (einsatz_id, personal_id) VALUES (?, ?)");
            foreach ($personalIds as $personalId) {
                $stmt->execute([$einsatzId, (int)$personalId]);
            }
            $this->db->commit();
            return true;
        } catch (\Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
    
    /**
     * Update personnel for operation
     */
    public function updatePersonnel($einsatzId, $personalIds) {
        $this->db->beginTransaction();
        try {
            // Delete existing
            $stmt = $this->db->prepare("DELETE FROM einsatz_personal WHERE einsatz_id = ?");
            $stmt->execute([$einsatzId]);
            
            // Insert new
            if (!empty($personalIds)) {
                $stmt = $this->db->prepare("INSERT INTO einsatz_personal (einsatz_id, personal_id) VALUES (?, ?)");
                foreach ($personalIds as $personalId) {
                    $stmt->execute([$einsatzId, (int)$personalId]);
                }
            }
            $this->db->commit();
            return true;
        } catch (\Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
    
    /**
     * Complete operation
     */
    public function complete($id) {
        // Add "Ende der Dokumentation" entry if not exists
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM einsatz_dokumentation WHERE einsatz_id = ? AND text = ?");
        $stmt->execute([$id, 'Ende der Dokumentation']);
        
        if ($stmt->fetchColumn() == 0) {
            $stmt = $this->db->prepare("SELECT MAX(zeilennummer) FROM einsatz_dokumentation WHERE einsatz_id = ?");
            $stmt->execute([$id]);
            $zeilennummer = (int)$stmt->fetchColumn() + 1;
            
            $stmt = $this->db->prepare("INSERT INTO einsatz_dokumentation (einsatz_id, zeilennummer, zeitpunkt, text) VALUES (?, ?, ?, ?)");
            $stmt->execute([$id, $zeilennummer, date('Y-m-d H:i:s'), 'Ende der Dokumentation']);
        }
        
        // Set end time
        $stmt = $this->db->prepare("SELECT endzeit FROM einsatz WHERE id = ?");
        $stmt->execute([$id]);
        $currentEnd = $stmt->fetchColumn();
        
        if (!$currentEnd) {
            $stmt = $this->db->prepare("UPDATE einsatz SET endzeit = ? WHERE id = ?");
            $stmt->execute([date('Y-m-d H:i:s'), $id]);
        }
        
        return true;
    }
    
    /**
     * Correct type, address and position of a running operation. Every change is written into the log.
     *
     * @param array{0: string, 1: string}|null $position Latitude and longitude or null to keep them
     */
    public function correct(int $id, string $einsatzart, string $adresse, ?array $position): void {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $old = $this->getWithPersonal($id);
            if ($old && empty($old['endzeit'])) {
                $entries = [];
                if ($einsatzart !== $old['einsatzart']) {
                    $entries[] = "Einsatzart geändert von „{$old['einsatzart']}“ in „{$einsatzart}“";
                }
                if ($adresse !== $old['adresse']) {
                    $entries[] = "Einsatzort geändert von „{$old['adresse']}“ in „{$adresse}“";
                }
                $data = ['einsatzart' => $einsatzart, 'adresse' => $adresse];
                if ($position !== null && ($position[0] !== (string)$old['gps_lat'] || $position[1] !== (string)$old['gps_lng'])) {
                    [$data['gps_lat'], $data['gps_lng']] = $position;
                    $before = (string)$old['gps_lat'] !== '' ? "von {$old['gps_lat']}, {$old['gps_lng']} in " : 'in ';
                    $entries[] = "Koordinaten geändert {$before}{$position[0]}, {$position[1]}";
                }
                if ($entries !== []) {
                    $this->update($id, $data);
                    foreach ($entries as $entry) {
                        (new Dokumentation())->addEntry($id, $entry);
                    }
                }
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }
    
    /**
     * Get the newest operation that is still running
     */
    public function getRunning() {
        return $this->db->query("SELECT * FROM einsatz WHERE endzeit IS NULL OR endzeit = '' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    }
    
    /**
     * @return string[] UAV-BOS missions that already belong to an operation
     */
    public function getLinkedMissionIds(): array {
        return array_map('strtolower', $this->db->query("SELECT uavbos_mission_id FROM einsatz WHERE uavbos_mission_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN));
    }
    
    /**
     * @return int|false ID of the running operation of this UAV-BOS mission
     */
    public function getRunningByMission(string $missionId) {
        $stmt = $this->db->prepare("SELECT id FROM einsatz WHERE LOWER(uavbos_mission_id) = LOWER(?) AND (endzeit IS NULL OR endzeit = '') ORDER BY id LIMIT 1");
        $stmt->execute([$missionId]);
        return $stmt->fetchColumn();
    }
    
    /**
     * Get last operation ID
     */
    public function getLastId() {
        $stmt = $this->db->query("SELECT id FROM einsatz ORDER BY id DESC LIMIT 1");
        return $stmt->fetchColumn();
    }
}
