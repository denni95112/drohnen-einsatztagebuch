<?php
/**
 * Simple PSR-4 Autoloader
 */

// Loaded first by every entry point: secure settings for the session cookie
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.use_strict_mode', '1');
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
        ini_set('session.cookie_secure', '1');
    }
}

spl_autoload_register(function ($class) {
    // Project-specific namespace prefix
    $prefix = 'App\\';
    
    // Base directory for the namespace prefix
    $base_dir = __DIR__ . '/';
    
    // Does the class use the namespace prefix?
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        // No, move to the next registered autoloader
        return;
    }
    
    // Get the relative class name
    $relative_class = substr($class, $len);
    
    // Replace the namespace prefix with the base directory, replace namespace
    // separators with directory separators in the relative class name, append
    // with .php
    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';
    
    // If the file exists, require it
    if (file_exists($file)) {
        require $file;
    }
});

// Times in the operation log must be local time. Order: config, php.ini, Germany.
(function () {
    $configFile = dirname(__DIR__) . '/config/config.php';
    $config = is_file($configFile) ? include $configFile : [];
    $timezone = is_array($config) ? ($config['timezone'] ?? '') : '';
    if ($timezone === '') {
        $timezone = (string)ini_get('date.timezone');
        // PHP reports UTC if nothing is configured
        if ($timezone === '' || $timezone === 'UTC') {
            $timezone = 'Europe/Berlin';
        }
    }
    if (!@date_default_timezone_set($timezone)) {
        date_default_timezone_set('Europe/Berlin');
    }
})();
