<?php
namespace App\Services;

/**
 * Tokens for pages without login. Each token opens exactly one operation and one page:
 * someone who may read the log does not automatically see the live positions.
 */
class ReadTokenService {
    public const LOG = 'einsatz';
    public const MONITOR = 'monitor';
    
    public static function getToken($einsatzId, string $page = self::LOG): string {
        $configPath = dirname(__DIR__, 2) . '/config/config.php';
        $config = is_file($configPath) ? include $configPath : [];
        $secret = (string)($config['read_token'] ?? '');
        if ($secret === '') {
            return '';
        }
        return substr(hash_hmac('sha256', $page . '-' . (int)$einsatzId, $secret), 0, 32);
    }
    
    public static function isValid($einsatzId, $token, string $page = self::LOG): bool {
        $expected = self::getToken($einsatzId, $page);
        return $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }
}
