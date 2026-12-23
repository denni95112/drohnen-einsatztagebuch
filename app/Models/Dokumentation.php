<?php
namespace App\Models;

use App\Utils\Validator;
use PDO;

/**
 * Dokumentation (Documentation) model
 */
class Dokumentation extends BaseModel {
    protected $table = 'einsatz_dokumentation';
    
    /**
     * Get documentation entries for operation
     */
    public function getByEinsatzId($einsatzId, $order = 'DESC') {
        $order = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';
        $stmt = $this->db->prepare("SELECT * FROM {$this->table} WHERE einsatz_id = ? ORDER BY zeilennummer {$order}");
        $stmt->execute([$einsatzId]);
        return array_map(function ($entry) {
            $entry['text'] = Validator::decodeStoredText($entry['text']);
            return $entry;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
    
    /**
     * Add documentation entry
     */
    public function addEntry($einsatzId, $text, ?string $zeitpunkt = null) {
        $zeitpunkt = $zeitpunkt ?? date('Y-m-d H:i:s');
        // One statement, so that simultaneous entries cannot get the same line number
        $stmt = $this->db->prepare("INSERT INTO {$this->table} (einsatz_id, zeilennummer, zeitpunkt, text)
            SELECT ?, COALESCE(MAX(zeilennummer), 0) + 1, ?, ? FROM {$this->table} WHERE einsatz_id = ?");
        $stmt->execute([$einsatzId, $zeitpunkt, $text, $einsatzId]);
        $id = $this->db->lastInsertId();
        
        $stmt = $this->db->prepare("SELECT zeilennummer FROM {$this->table} WHERE id = ?");
        $stmt->execute([$id]);
        $zeilennummer = (int)$stmt->fetchColumn();
        
        return [
            'id' => $id,
            'zeilennummer' => $zeilennummer,
            'zeitpunkt' => $zeitpunkt,
            'text' => $text
        ];
    }
}
