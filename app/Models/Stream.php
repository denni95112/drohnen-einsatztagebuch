<?php
namespace App\Models;

use PDO;

/**
 * Links to embedded live streams. einsatz_id NULL = fixed link for every operation.
 */
class Stream extends BaseModel {
    protected $table = 'streams';
    
    /**
     * Fixed links first, then those of the operation
     *
     * @return array<int, array{id: int, name: string, url: string, fixed: bool}>
     */
    public function getForEinsatz(?int $einsatzId): array {
        $stmt = $this->db->prepare("SELECT * FROM {$this->table} WHERE einsatz_id IS NULL OR einsatz_id = ? ORDER BY einsatz_id IS NOT NULL, id");
        $stmt->execute([$einsatzId]);
        return array_map(static function (array $row): array {
            return ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'url' => (string)$row['url'], 'fixed' => $row['einsatz_id'] === null];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
    
    /**
     * Accepts a link or a pasted <iframe> code.
     *
     * @return string|null https link or null
     */
    public static function parseUrl(string $input): ?string {
        $input = trim($input);
        if (preg_match('/<iframe\b[^>]*?\bsrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $input, $match)) {
            $input = trim(html_entity_decode(($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? ''), ENT_QUOTES, 'UTF-8'));
        }
        $parts = parse_url($input);
        if (strlen($input) > 1000 || preg_match('/[\s<>"\']/', $input) || !filter_var($input, FILTER_VALIDATE_URL)
            || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user'])) {
            return null;
        }
        // A page of this app in the frame would have the rights of the viewer
        $ownHost = strtolower((string)parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
        return strtolower($parts['host']) === $ownHost ? null : $input;
    }
    
    /**
     * @return string|null Error message or null
     */
    public function add(?int $einsatzId, string $name, string $input): ?string {
        $url = self::parseUrl($input);
        if ($url === null) {
            return 'Der Link ist ungültig. Füge den Freigabe-Link ein, er muss mit https:// beginnen.';
        }
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if (preg_match('/^.{61,}/us', $name)) {
            return 'Der Name darf höchstens 60 Zeichen haben.';
        }
        foreach ($this->getForEinsatz($einsatzId) as $stream) {
            if ($stream['url'] === $url) {
                return 'Dieser Stream ist schon eingetragen: ' . $stream['name'];
            }
        }
        $this->create(['einsatz_id' => $einsatzId, 'name' => $name !== '' ? $name : 'Stream ' . (count($this->getForEinsatz($einsatzId)) + 1), 'url' => $url]);
        return null;
    }
}
