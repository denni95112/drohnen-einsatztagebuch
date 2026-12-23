<?php
namespace App\Services;

/**
 * Tokens for the read-only view. Each token opens exactly one operation.
 */
class ReadTokenService {
    public static function getToken($einsatzId): string {
        $configPath = dirname(__DIR__, 2) . '/config/config.php';
        $config = is_file($configPath) ? include $configPath : [];
        $secret = (string)($config['read_token'] ?? '');
        if ($secret === '') {
            return '';
        }
        return substr(hash_hmac('sha256', 'einsatz-' . (int)$einsatzId, $secret), 0, 32);
    }
    
    public static function isValid($einsatzId, $token): bool {
        $expected = self::getToken($einsatzId);
        return $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }
}
