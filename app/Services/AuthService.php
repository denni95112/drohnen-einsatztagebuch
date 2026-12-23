<?php
namespace App\Services;

use App\Utils\Database;

/**
 * Authentication service
 * Extracted from auth.php
 */
class AuthService {
    private static $config = null;
    
    private static function getConfig() {
        if (self::$config === null) {
            $configPath = dirname(__DIR__, 2) . '/config/config.php';
            if (file_exists($configPath)) {
                self::$config = include $configPath;
            } else {
                self::$config = [];
            }
        }
        return self::$config;
    }
    
    /**
     * Start the session with secure cookie settings
     */
    private static function startSession(): void {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }
    
    /**
     * Fingerprint of the current passwords. Logins end when a password changes.
     */
    private static function getFingerprint(bool $admin): string {
        $config = self::getConfig();
        return hash('sha256', (string)($config[$admin ? 'admin_password_hash' : 'password_hash'] ?? ''));
    }
    
    /**
     * Check if user is authenticated
     */
    public static function isAuthenticated() {
        self::startSession();
        return self::hasValidSession() || self::loginFromCookie();
    }
    
    /**
     * Check if admin is authenticated
     */
    public static function isAdminAuthenticated() {
        self::startSession();
        return (self::hasValidSession() || self::loginFromCookie())
            && isset($_SESSION['adminloggedin']) && $_SESSION['adminloggedin'] === true;
    }
    
    /**
     * Check the login in the session
     */
    private static function hasValidSession(): bool {
        if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
            return false;
        }
        $isAdmin = !empty($_SESSION['adminloggedin']);
        if (hash_equals(self::getFingerprint($isAdmin), (string)($_SESSION['login_fingerprint'] ?? ''))) {
            return true;
        }
        unset($_SESSION['loggedin'], $_SESSION['adminloggedin'], $_SESSION['login_fingerprint']);
        return false;
    }
    
    /**
     * Log in with the random token from the "remember me" cookie
     */
    private static function loginFromCookie(): bool {
        $name = self::getConfig()['token_name'] ?? '';
        if ($name === '' || !isset($_COOKIE[$name]) || !is_string($_COOKIE[$name])) {
            return false;
        }
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare('SELECT is_admin, fingerprint FROM auth_tokens WHERE token_hash = ? AND expires_at > ?');
        $stmt->execute([hash('sha256', $_COOKIE[$name]), time()]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        
        if (!$row || !hash_equals(self::getFingerprint((bool)$row['is_admin']), (string)$row['fingerprint'])) {
            // Also removes cookies of older versions, which contained the password
            self::deleteCookie($name);
            unset($_COOKIE[$name]);
            return false;
        }
        self::setSessionLogin((bool)$row['is_admin']);
        return true;
    }
    
    private static function setSessionLogin(bool $isAdmin): void {
        $_SESSION['loggedin'] = true;
        $_SESSION['adminloggedin'] = $isAdmin;
        $_SESSION['login_fingerprint'] = self::getFingerprint($isAdmin);
    }
    
    private static function deleteCookie(string $name): void {
        if (!headers_sent()) {
            setcookie($name, '', ['expires' => time() - 3600, 'path' => '/']);
        }
    }
    
    /**
     * Require authentication
     */
    public static function requireAuth() {
        if (!self::isAuthenticated()) {
            header('Location: /public/index.php?page=login');
            exit();
        }
    }
    
    /**
     * Require admin authentication
     */
    public static function requireAdminAuth() {
        if (!self::isAdminAuthenticated()) {
            header('Location: /public/index.php?page=index');
            exit();
        }
    }
    
    /**
     * Set a login cookie with a random token. The database only stores its hash.
     */
    private static function setLoginCookie(bool $isAdmin): void {
        $token = bin2hex(random_bytes(32));
        $expires = time() + (30 * 24 * 60 * 60);
        
        $db = Database::getInstance()->getConnection();
        $db->prepare('DELETE FROM auth_tokens WHERE expires_at < ?')->execute([time()]);
        $db->prepare('INSERT INTO auth_tokens (token_hash, is_admin, fingerprint, expires_at) VALUES (?, ?, ?, ?)')
            ->execute([hash('sha256', $token), $isAdmin ? 1 : 0, self::getFingerprint($isAdmin), $expires]);
        
        setcookie(self::getConfig()['token_name'], $token, [
            'expires' => $expires,
            'path' => '/',
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
    
    /**
     * Logout user
     */
    public static function logout() {
        self::startSession();
        $name = self::getConfig()['token_name'] ?? '';
        if ($name !== '') {
            if (isset($_COOKIE[$name]) && is_string($_COOKIE[$name])) {
                Database::getInstance()->getConnection()
                    ->prepare('DELETE FROM auth_tokens WHERE token_hash = ?')
                    ->execute([hash('sha256', $_COOKIE[$name])]);
            }
            self::deleteCookie($name);
        }
        $_SESSION = [];
        session_destroy();
    }
    
    /**
     * Hash a new password
     */
    public static function hashPassword(string $password): string {
        return password_hash($password, PASSWORD_DEFAULT);
    }
    
    /**
     * Check a password against the config. Old unsalted SHA-256 hashes are replaced on success.
     */
    private static function verifyPassword(string $password, string $configKey): bool {
        $stored = (string)(self::getConfig()[$configKey] ?? '');
        if (strlen($stored) === 64 && ctype_xdigit($stored)) {
            if (!hash_equals($stored, hash('sha256', $password))) {
                return false;
            }
            require_once dirname(__DIR__, 2) . '/utils.php';
            $newHash = self::hashPassword($password);
            if (updateConfig($configKey, $newHash)) {
                self::$config[$configKey] = $newHash;
                self::invalidateConfigCache();
            }
            return true;
        }
        return $stored !== '' && password_verify($password, $stored);
    }
    
    /**
     * The next request must not read an old password hash from the PHP code cache
     */
    private static function invalidateConfigCache(): void {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate(dirname(__DIR__, 2) . '/config/config.php', true);
        }
    }
    
    /**
     * Failed logins per IP address: 5 within 15 minutes, then blocked until they expire
     */
    public static function isLoginBlocked(): bool {
        $db = Database::getInstance()->getConnection();
        $db->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')->execute([time() - 900]);
        $stmt = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip_address = ?');
        $stmt->execute([$_SERVER['REMOTE_ADDR'] ?? 'unknown']);
        return (int)$stmt->fetchColumn() >= 5;
    }
    
    /**
     * Login user
     */
    public static function login($password) {
        self::startSession();
        $password = is_string($password) ? $password : '';
        
        if ($password === '' || self::isLoginBlocked()) {
            return false;
        }
        
        $db = Database::getInstance()->getConnection();
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $isAdmin = self::verifyPassword($password, 'admin_password_hash');
        
        if (!$isAdmin && !self::verifyPassword($password, 'password_hash')) {
            $db->prepare('INSERT INTO login_attempts (ip_address, attempted_at) VALUES (?, ?)')->execute([$ip, time()]);
            return false;
        }
        
        $db->prepare('DELETE FROM login_attempts WHERE ip_address = ?')->execute([$ip]);
        session_regenerate_id(true);
        self::setSessionLogin($isAdmin);
        self::setLoginCookie($isAdmin);
        session_write_close();
        return true;
    }
    
    /**
     * Keep the current admin logged in after changing the admin password
     */
    public static function refreshAfterPasswordChange(array $config): void {
        self::$config = $config;
        self::invalidateConfigCache();
        self::setSessionLogin(true);
        self::setLoginCookie(true);
    }
}
