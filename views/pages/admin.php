<?php
/**
 * Admin page view
 */
require_once dirname(__DIR__, 2) . '/bootstrap.php';

use App\Models\Drohne;
use App\Models\Stream;
use App\Services\AuthService;
use App\Services\DashboardApiService;
use App\Services\FlightTimeService;
use App\Services\UavBosApiService;
use App\Utils\Database;
use App\Utils\HttpTransport;

AuthService::requireAdminAuth();
requireCSRFToken();

// Saving writes back the whole config, so never start from an outdated cached version
if (function_exists('opcache_invalidate')) {
    @opcache_invalidate(dirname(__DIR__, 2) . '/config/config.php', true);
}
$config = include dirname(__DIR__, 2) . '/config/config.php';

// AJAX: Test Dashboard API (before DB — avoids 500 if SQLite fails; test does not need DB)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && $_POST['ajax'] === 'test_dashboard_api') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $url = trim($_POST['dashboard_api_url'] ?? '');
        $token = trim($_POST['dashboard_api_token'] ?? '');
        if ($url === '') {
            echo json_encode(['success' => false, 'error' => 'Trage zuerst die Adresse ein.']);
            exit;
        }
        if ($token === '') {
            $token = trim($config['dashboard_api_token'] ?? '');
        }
        if ($token === '') {
            echo json_encode(['success' => false, 'error' => 'Trage zuerst den API-Token ein.']);
            exit;
        }
        $baseUrl = rtrim(preg_replace('#/+$#', '', $url), '/');
        $testUrl = $baseUrl . '/api/pilots.php?action=list';
        $insecure = HttpTransport::isLocalDevUrl($baseUrl);
        $req = HttpTransport::request(
            $testUrl,
            'GET',
            [
                'Authorization: Bearer ' . $token,
                'Accept: application/json',
            ],
            null,
            10,
            $insecure
        );
        $response = $req['body'];
        $httpCode = $req['http_code'];
        if ($response === false) {
            echo json_encode(['success' => false, 'error' => 'Verbindung fehlgeschlagen: ' . ($req['error'] ?: 'Unbekannter Fehler')]);
            exit;
        }
        $data = json_decode($response, true);
        if ($httpCode === 200 && isset($data['success']) && $data['success'] === true) {
            echo json_encode(['success' => true, 'message' => 'Verbindung erfolgreich.']);
            exit;
        }
        $errMsg = is_array($data) && isset($data['error']) ? $data['error'] : ('HTTP ' . $httpCode);
        echo json_encode(['success' => false, 'error' => $errMsg]);
        exit;
    } catch (\Throwable $e) {
        echo json_encode(['success' => false, 'error' => 'Serverfehler: ' . $e->getMessage()]);
        exit;
    }
}

// AJAX: Test UAV-BOS with the values in the form, also before the connection is switched on
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === 'test_uavbos_api') {
    header('Content-Type: application/json; charset=utf-8');
    $token = trim((string)($_POST['uavbos_api_token'] ?? '')) ?: (string)($config['uav_bos']['api_token'] ?? '');
    echo json_encode(UavBosApiService::testConnection((string)($_POST['uavbos_api_url'] ?? ''), $token), JSON_UNESCAPED_UNICODE);
    exit;
}

$db = Database::getInstance()->getConnection();

// Library installation functions (reused from setup.php logic)
if (!function_exists('getAllLibraries')) {
    function getAllLibraries() {
        return [
            'dompdf' => [
                'path' => dirname(__DIR__, 2) . '/lib/dompdf/autoload.inc.php',
                'name' => 'dompdf',
                'url' => 'https://github.com/dompdf/dompdf/releases/download/v3.1.4/dompdf-3.1.4.zip',
                'github_api' => 'null'
            ],
            'phpqrcode' => [
                'path' => dirname(__DIR__, 2) . '/lib/phpqrcode/qrlib.php',
                'name' => 'phpqrcode',
                'url' => 'https://github.com/t0k4rt/phpqrcode/archive/refs/heads/master.zip',
                'github_api' => null
            ]
        ];
    }
}

if (!function_exists('rmdir_recursive')) {
    function rmdir_recursive($dir) {
        if (!is_dir($dir)) return;
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? rmdir_recursive($path) : unlink($path);
        }
        rmdir($dir);
    }
}

if (!function_exists('findLibraryPath')) {
    function findLibraryPath($dir, $libName) {
        if (!is_dir($dir)) return null;
        $files = scandir($dir);
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') continue;
            $fullPath = $dir . '/' . $file;
            if ($libName === 'dompdf') {
                if (file_exists($fullPath . '/autoload.inc.php')) {
                    return $fullPath;
                }
                if (file_exists($fullPath . '/vendor/autoload.php')) {
                    return $fullPath;
                }
                if (is_dir($fullPath)) {
                    $found = findLibraryPath($fullPath, $libName);
                    if ($found) return $found;
                }
            } elseif ($libName === 'phpqrcode') {
                if (file_exists($fullPath . '/qrlib.php')) {
                    return $fullPath;
                }
                if (is_dir($fullPath)) {
                    $found = findLibraryPath($fullPath, $libName);
                    if ($found) return $found;
                }
            }
        }
        return null;
    }
}

if (!function_exists('downloadLibrary')) {
    function downloadLibrary($libInfo, $libDir) {
        if (!is_dir($libDir)) {
            if (!mkdir($libDir, 0755, true)) {
                return ['success' => false, 'error' => "Konnte Verzeichnis $libDir nicht erstellen"];
            }
        }
        
        if (!function_exists('curl_init')) {
            return ['success' => false, 'error' => 'cURL ist nicht verfügbar. Bitte installiere die PHP cURL Extension.'];
        }
        
        $tempFile = tempnam(sys_get_temp_dir(), 'lib_download_');
        $fp = fopen($tempFile, 'w');
        
        if (!$fp) {
            return ['success' => false, 'error' => "Konnte temporäre Datei nicht erstellen"];
        }
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $libInfo['url']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_FILE, $fp);
        curl_setopt($ch, CURLOPT_USERAGENT, 'PHP Library Downloader');
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        
        $caBundlePaths = [
            dirname(__DIR__, 2) . '/cacert.pem',
            ini_get('curl.cainfo'),
            ini_get('openssl.cafile'),
        ];
        
        // Always verify the server: the downloaded code is executed.
        // Without a file from this list, cURL uses the certificates of the system.
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        foreach ($caBundlePaths as $caPath) {
            if ($caPath && file_exists($caPath)) {
                curl_setopt($ch, CURLOPT_CAINFO, $caPath);
                break;
            }
        }
        
        $success = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        fclose($fp);
        
        if (!$success || $httpCode !== 200) {
            @unlink($tempFile);
            return ['success' => false, 'error' => "Download fehlgeschlagen: " . ($error ?: "HTTP $httpCode")];
        }
        
        if (!file_exists($tempFile) || filesize($tempFile) === 0) {
            @unlink($tempFile);
            return ['success' => false, 'error' => "Download-Datei ist leer oder fehlt"];
        }
        
        $extractPath = $libDir . '/' . $libInfo['name'] . '_temp';
        if (is_dir($extractPath)) {
            rmdir_recursive($extractPath);
        }
        mkdir($extractPath, 0755, true);
        
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($tempFile) !== TRUE) {
                @unlink($tempFile);
                rmdir_recursive($extractPath);
                return ['success' => false, 'error' => 'Konnte ZIP-Datei nicht öffnen'];
            }
            $zip->extractTo($extractPath);
            $zip->close();
            @unlink($tempFile);
        } else {
            $unzipCommand = 'unzip';
            $unzipPath = null;
            $whichUnzip = shell_exec('which unzip 2>/dev/null');
            if ($whichUnzip) {
                $unzipPath = trim($whichUnzip);
            } elseif (shell_exec('command -v unzip 2>/dev/null')) {
                $unzipPath = 'unzip';
            }
            
            if ($unzipPath) {
                $tempFileEscaped = escapeshellarg($tempFile);
                $extractPathEscaped = escapeshellarg($extractPath);
                $command = "$unzipPath -q $tempFileEscaped -d $extractPathEscaped 2>&1";
                $output = [];
                $returnVar = 0;
                exec($command, $output, $returnVar);
                
                @unlink($tempFile);
                
                if ($returnVar !== 0) {
                    rmdir_recursive($extractPath);
                    return ['success' => false, 'error' => 'ZIP-Extraktion fehlgeschlagen: ' . implode("\n", $output)];
                }
            } else {
                @unlink($tempFile);
                rmdir_recursive($extractPath);
                return ['success' => false, 'error' => 'ZipArchive ist nicht verfügbar und unzip-Befehl wurde nicht gefunden.'];
            }
        }
        
        $files = scandir($extractPath);
        $actualLibPath = null;
        
        if ($libInfo['name'] === 'dompdf' && (file_exists($extractPath . '/autoload.inc.php') || file_exists($extractPath . '/vendor/autoload.php'))) {
            $actualLibPath = $extractPath;
        } elseif ($libInfo['name'] === 'phpqrcode' && file_exists($extractPath . '/qrlib.php')) {
            $actualLibPath = $extractPath;
        } else {
            $actualLibPath = findLibraryPath($extractPath, $libInfo['name']);
            
            if (!$actualLibPath) {
                foreach ($files as $file) {
                    if ($file === '.' || $file === '..') continue;
                    $fullPath = $extractPath . '/' . $file;
                    if (is_dir($fullPath) && (strpos($file, $libInfo['name']) !== false || strpos($file, 'dompdf') !== false || strpos($file, 'phpqrcode') !== false)) {
                        $actualLibPath = findLibraryPath($fullPath, $libInfo['name']);
                        if ($actualLibPath) break;
                    }
                }
            }
        }
        
        if (!$actualLibPath) {
            rmdir_recursive($extractPath);
            return ['success' => false, 'error' => 'Bibliotheksverzeichnis in ZIP nicht gefunden'];
        }
        
        $finalPath = $libDir . '/' . $libInfo['name'];
        if (is_dir($finalPath)) {
            rmdir_recursive($finalPath);
        }
        
        if (!rename($actualLibPath, $finalPath)) {
            rmdir_recursive($extractPath);
            return ['success' => false, 'error' => 'Konnte Bibliothek nicht nach ' . $finalPath . ' verschieben'];
        }
        
        if (is_dir($extractPath)) {
            rmdir_recursive($extractPath);
        }
        
        return ['success' => true];
    }
}

// Handle library reinstallation (AJAX)
$isAjaxRequest = ($_SERVER['REQUEST_METHOD'] === 'POST' && 
                 (!empty($_POST['ajax']) || 
                  (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')));
$isReinstallLibs = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reinstall_libs']));

if ($isAjaxRequest && $isReinstallLibs) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8', true);
        header('Cache-Control: no-cache, must-revalidate', true);
        header('X-Content-Type-Options: nosniff', true);
    }
    ob_start();
    
    try {
        $allLibs = getAllLibraries();
        $libDir = dirname(__DIR__, 2) . '/lib';
        $results = [];
        
        foreach ($allLibs as $key => $lib) {
            if (isset($_POST['lib_' . $key]) && $_POST['lib_' . $key] === '1') {
                $result = downloadLibrary($lib, $libDir);
                $results[$key] = $result;
            }
        }
        
        $output = ob_get_clean();
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        
        $response = [
            'results' => $results,
            'all_libs' => getAllLibraries()
        ];
        
        if (!empty($output) && trim($output) !== '') {
            $response['debug_output'] = substr($output, 0, 500);
        }
        
        echo json_encode($response, JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Throwable $e) {
        $output = ob_get_clean();
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        
        echo json_encode([
            'results' => [],
            'error' => 'Ein Fehler ist aufgetreten: ' . $e->getMessage()
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// Handle library reinstallation (non-AJAX)
if ($isReinstallLibs && !$isAjaxRequest) {
    $allLibs = getAllLibraries();
    $libDir = dirname(__DIR__, 2) . '/lib';
    $success = true;
    
    foreach ($allLibs as $key => $lib) {
        if (isset($_POST['lib_' . $key]) && $_POST['lib_' . $key] === '1') {
            $result = downloadLibrary($lib, $libDir);
            if (!$result['success']) {
                $success = false;
                break;
            }
        }
    }
    
    if ($success) {
        header("Location: /public/index.php?page=admin&success=libs_reinstalled");
    } else {
        header("Location: /public/index.php?page=admin&error=libs_reinstall_failed");
    }
    exit;
}

$configPath = dirname(__DIR__, 2) . '/config/config.php';
$databasePath = isset($config['database_path']) ? $config['database_path'] : 'einsatzbuch.db';
if (is_absolute_path($databasePath)) {
    $dbFile = $databasePath;
} else {
    $dbFile = dirname(__DIR__, 2) . '/' . $databasePath;
}

if (isset($_POST['delete_all_einsaetze'])) {
    $db->beginTransaction();
    try {
        $db->exec("DELETE FROM einsatz_dokumentation");
        $db->exec("DELETE FROM einsatz_personal");
        $db->exec("DELETE FROM uavbos_height_state");
        $db->exec("DELETE FROM uavbos_cache");
        $db->exec("DELETE FROM streams WHERE einsatz_id IS NOT NULL");
        $db->exec("DELETE FROM einsatz");
        $db->commit();
        header("Location: /public/index.php?page=admin&success=einsaetze_geloescht");
        exit;
    } catch (Exception $e) {
        $db->rollBack();
        die("Fehler beim Löschen: " . $e->getMessage());
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['download_db'])) {
    if (file_exists($dbFile)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="einsatztagebuch_backup.db"');
        readfile($dbFile);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['db_upload'])) {
    // Check before replacing the current database
    $uploadValid = false;
    if ($_FILES['db_upload']['error'] == 0
        && file_get_contents($_FILES['db_upload']['tmp_name'], false, null, 0, 15) === 'SQLite format 3') {
        try {
            $checkDb = new PDO('sqlite:' . $_FILES['db_upload']['tmp_name']);
            $checkDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $uploadValid = $checkDb->query('PRAGMA quick_check')->fetchColumn() === 'ok'
                && (int)$checkDb->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('einsatz', 'personal', 'einsatz_dokumentation')")->fetchColumn() === 3;
            $checkDb = null;
        } catch (PDOException $e) {
            $uploadValid = false;
        }
    }
    if ($uploadValid && move_uploaded_file($_FILES['db_upload']['tmp_name'], $dbFile)) {
        header("Location: /public/index.php?page=admin&success=db_hochgeladen");
    } else {
        header("Location: /public/index.php?page=admin&error=db_ungueltig");
    }
    exit;
}

if (isset($_POST['delete_db']) && file_exists($dbFile)) {
    unlink($dbFile);
    header("Location: /public/index.php?page=admin&success=db_geloescht");
    exit;
}

if (isset($_POST['create_db']) && !file_exists($dbFile)) {
    require_once 'db.php';
        header("Location: /public/index.php?page=admin&success=db_neu_erstellt");
    exit;
}

if (isset($_POST['update_unit'])) {
    $config['navigation_title'] = trim($_POST['einheit']);
    $tempPath = $configPath . '.tmp';
    $configContent = "<?php\nreturn " . var_export($config, true) . ";\n";
    if (file_put_contents($tempPath, $configContent) !== false) {
        if (rename($tempPath, $configPath)) {
            header("Location: /public/index.php?page=admin&success=einheit_geaendert");
            exit;
        } else {
            @unlink($tempPath);
            die("Fehler beim Speichern der Konfiguration");
        }
    } else {
        die("Fehler beim Schreiben der Konfiguration");
    }
}

if (isset($_POST['update_password'])) {
    $config['admin_password_hash'] = AuthService::hashPassword($_POST['admin_passwort']);
    $tempPath = $configPath . '.tmp';
    $configContent = "<?php\nreturn " . var_export($config, true) . ";\n";
    if (file_put_contents($tempPath, $configContent) !== false) {
        if (rename($tempPath, $configPath)) {
            AuthService::refreshAfterPasswordChange($config);
            header("Location: /public/index.php?page=admin&success=passwort_geaendert");
            exit;
        } else {
            @unlink($tempPath);
            die("Fehler beim Speichern der Konfiguration");
        }
    } else {
        die("Fehler beim Schreiben der Konfiguration");
    }
}

$streamError = null;
if (isset($_POST['add_stream'])) {
    $streamError = (new Stream())->add(null, (string)($_POST['stream_name'] ?? ''), (string)($_POST['stream_url'] ?? ''));
    if ($streamError === null) {
        header("Location: /public/index.php?page=admin&success=stream_gespeichert");
        exit;
    }
}

if (isset($_POST['delete_stream'])) {
    $stream = (new Stream())->find((int)$_POST['delete_stream']);
    if ($stream && $stream['einsatz_id'] === null) {
        (new Stream())->delete($stream['id']);
    }
    header("Location: /public/index.php?page=admin&success=stream_geloescht");
    exit;
}

if (isset($_POST['create_flight_time_token']) || isset($_POST['delete_flight_time_token'])) {
    require_once dirname(__DIR__, 2) . '/utils.php';
    $token = isset($_POST['create_flight_time_token']) ? FlightTimeService::createToken() : '';
    if (updateConfig('flight_time_token_hash', $token === '' ? '' : FlightTimeService::hashToken($token))) {
        // Only its hash is stored, so it can be shown just once
        $_SESSION['flight_time_token'] = $token;
        header("Location: /public/index.php?page=admin&success=" . ($token === '' ? 'flugzeit_aus' : 'flugzeit_an') . '#flugzeit');
        exit;
    }
}

if (isset($_POST['save_beta_updates'])) {
    require_once dirname(__DIR__, 2) . '/utils.php';
    if (updateConfig('beta_updates', !empty($_POST['beta_updates']))) {
        header("Location: /public/index.php?page=admin&success=" . (!empty($_POST['beta_updates']) ? 'beta_an' : 'beta_aus'));
        exit;
    }
}

if (isset($_POST['save_dashboard_api'])) {
    require_once dirname(__DIR__, 2) . '/utils.php';
    $apiUrl = trim($_POST['dashboard_api_url'] ?? '');
    $apiToken = trim($_POST['dashboard_api_token'] ?? '');
    $configPath = dirname(__DIR__, 2) . '/config/config.php';
    $configToWrite = file_exists($configPath) ? (array) include $configPath : [];
    $configToWrite['dashboard_api_url'] = $apiUrl;
    if ($apiToken !== '') {
        $configToWrite['dashboard_api_token'] = $apiToken;
    }
    if (writeConfig($configToWrite)) {
        header("Location: /public/index.php?page=admin&success=dashboard_api_gespeichert");
        exit;
    }
}

if (isset($_POST['save_uavbos_api'])) {
    require_once dirname(__DIR__, 2) . '/utils.php';
    $configToWrite = (array)include $configPath;
    $uavBos = is_array($configToWrite['uav_bos'] ?? null) ? $configToWrite['uav_bos'] : [];
    $uavBos['enabled'] = isset($_POST['uavbos_enabled']);
    $uavBos['api_url'] = UavBosApiService::normalizeBaseUrl((string)($_POST['uavbos_api_url'] ?? ''));
    if (trim((string)($_POST['uavbos_api_token'] ?? '')) !== '') {
        $uavBos['api_token'] = trim($_POST['uavbos_api_token']);
    }
    $configToWrite['uav_bos'] = $uavBos;
    if (trim((string)($_POST['locationiq_api_key'] ?? '')) !== '') {
        $configToWrite['locationiq'] = ['api_key' => trim($_POST['locationiq_api_key'])];
    }
    if (writeConfig($configToWrite)) {
        header("Location: /public/index.php?page=admin&success=uavbos_gespeichert");
        exit;
    }
}

if (isset($_POST['save_uavbos_drone_mappings'])) {
    foreach ((array)($_POST['uavbos_drone_map'] ?? []) as $droneId => $deviceId) {
        $deviceId = is_string($deviceId) ? trim($deviceId) : '';
        if ($deviceId === '' || preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $deviceId)) {
            (new Drohne())->saveUavBosDeviceMapping((int)$droneId, $deviceId !== '' ? $deviceId : null);
        }
    }
    header("Location: /public/index.php?page=admin&success=uavbos_drohnen_gespeichert");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
    $extension = getLogoExtension($_FILES['logo']);
    
    if ($extension !== null) {
        $uploadDir = dirname(__DIR__, 2) . '/uploads/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        
        $logoFullPath = dirname(__DIR__, 2) . '/' . ($config['logo_path'] ?? '');
        if (!empty($config['logo_path']) && file_exists($logoFullPath)) {
            @unlink($logoFullPath);
        }
        
        $fileName = 'logo_' . time() . '_' . uniqid() . '.' . $extension;
        $filePath = $uploadDir . $fileName;
        
        if (move_uploaded_file($_FILES['logo']['tmp_name'], $filePath)) {
            $config['logo_path'] = 'uploads/' . $fileName;
            $tempPath = $configPath . '.tmp';
            $configContent = "<?php\nreturn " . var_export($config, true) . ";\n";
            if (file_put_contents($tempPath, $configContent) !== false) {
                if (rename($tempPath, $configPath)) {
                    header("Location: /public/index.php?page=admin&success=logo_geaendert");
                    exit;
                } else {
                    @unlink($tempPath);
                    die("Fehler beim Speichern der Konfiguration");
                }
            } else {
                die("Fehler beim Schreiben der Konfiguration");
            }
        }
    }
}

if (isset($_POST['delete_logo']) && !empty($config['logo_path'])) {
    $logoFullPath = dirname(__DIR__, 2) . '/' . $config['logo_path'];
    if (file_exists($logoFullPath)) {
        @unlink($logoFullPath);
    }
    unset($config['logo_path']);
    $tempPath = $configPath . '.tmp';
    $configContent = "<?php\nreturn " . var_export($config, true) . ";\n";
    if (file_put_contents($tempPath, $configContent) !== false) {
        if (rename($tempPath, $configPath)) {
            header("Location: /public/index.php?page=admin&success=logo_geloescht");
            exit;
        } else {
            @unlink($tempPath);
            die("Fehler beim Speichern der Konfiguration");
        }
    } else {
        die("Fehler beim Schreiben der Konfiguration");
    }
}

$dbExists = file_exists($dbFile);
$hasStoredLogo = !empty($config['logo_path']) && file_exists(dirname(__DIR__, 2) . '/' . $config['logo_path']);
$dashboardApiUrl = (string)($config['dashboard_api_url'] ?? '');
$dashboardApiTokenSet = !empty($config['dashboard_api_token']);
$dashboardApiConnected = $dashboardApiUrl !== '' && $dashboardApiTokenSet;
$adminUrl = '/public/index.php?page=admin';

$uavBosConfig = is_array($config['uav_bos'] ?? null) ? $config['uav_bos'] : [];
$uavBosUrl = (string)($uavBosConfig['api_url'] ?? '');
$uavBosUrl = $uavBosUrl === 'URL' ? '' : UavBosApiService::normalizeBaseUrl($uavBosUrl); // 'URL', 'TOKEN': placeholders of the example config
$uavBosTokenSet = !in_array($uavBosConfig['api_token'] ?? '', ['', 'TOKEN'], true);
$uavBosSwitchedOn = ($uavBosConfig['enabled'] ?? false) === true;
$locationIqSet = !in_array($config['locationiq']['api_key'] ?? '', ['', 'YOUR_LOCATIONIQ_API_KEY'], true);
$localDrones = (new Drohne())->getAllOrdered();
// Saved keys are never sent to the browser, the dots only show that there is one
$savedKey = ' placeholder="••••••••••••••••"';
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verwaltung - Einsatztagebuch</title>
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('css/admin.css') ?>">
</head>
<body>
<?php include dirname(__DIR__) . '/layouts/header.php'; ?>
<main>
<div class="page-title"><h1>Verwaltung</h1></div>

<?php if ($_SERVER['REQUEST_METHOD'] === 'POST'): // Every successful action above redirects ?>
    <div class="error-message" role="alert">Das hat nicht geklappt, es wurde nichts geändert. Prüfe bei Dateien das Format und die Größe (höchstens <?= htmlspecialchars(ini_get('upload_max_filesize')) ?>B) und ob der Server in den Ordner config schreiben darf.</div>
<?php elseif (isset($_GET['error'])): ?>
    <div class="error-message" role="alert">
        <?php
        $errorMessages = [
            "libs_reinstall_failed" => "Die Bibliotheken konnten nicht installiert werden. Prüfe, ob der Server GitHub erreicht, und versuche es noch einmal.",
            "db_ungueltig" => "Die Datei ist keine gültige Datenbank dieser App. Es wurde nichts geändert."
        ];
        echo $errorMessages[$_GET['error']] ?? "Das hat nicht geklappt. Versuche es noch einmal.";
        ?>
    </div>
<?php elseif (isset($_GET['success'])): ?>
    <div class="success-message" role="status">
        <?php
        $messages = [
            "einsaetze_geloescht" => "Alle Einsätze wurden gelöscht.",
            "db_hochgeladen" => "Die Datenbank wurde hochgeladen.",
            "db_geloescht" => "Die Datenbank wurde gelöscht.",
            "db_neu_erstellt" => "Die Datenbank wurde neu angelegt.",
            "einheit_geaendert" => "Der Name der Einheit wurde geändert.",
            "stream_gespeichert" => "Der Stream wurde gespeichert. Er steht jetzt in jedem laufenden Einsatz.",
            "stream_geloescht" => "Der Stream wurde entfernt.",
            "flugzeit_an" => "Das neue Token gilt ab sofort. Du findest es unter „Flugzeit-Kalkulation“.",
            "flugzeit_aus" => "Die Schnittstelle für die Flugzeit-Kalkulation ist abgeschaltet.",
            "beta_an" => "Beta-Versionen werden jetzt als Update angeboten.",
            "beta_aus" => "Es werden nur noch fertige Versionen als Update angeboten.",
            "passwort_geaendert" => "Das Admin-Passwort wurde geändert.",
            "uavbos_gespeichert" => "Die Verbindung zu UAV-BOS wurde gespeichert.",
            "uavbos_drohnen_gespeichert" => "Die Zuordnung der Drohnen wurde gespeichert.",
            "logo_geaendert" => "Das Logo wurde hochgeladen.",
            "logo_geloescht" => "Das Logo wurde gelöscht.",
            "libs_reinstalled" => "Die Bibliotheken wurden neu installiert.",
            "dashboard_api_gespeichert" => $dashboardApiConnected
                ? "Die Verbindung wurde gespeichert. Personal und Drohnen kommen jetzt aus dem Flug- und Dienstbuch."
                : "Die Einstellungen wurden gespeichert. Für die Verbindung fehlt noch " . ($dashboardApiUrl === '' ? "die Adresse." : "der Token.")
        ];
        echo $messages[$_GET['success']] ?? "Gespeichert.";
        ?>
    </div>
<?php endif; ?>

<div class="admin-sections">
    <!-- Datenbank -->
    <section class="card pad stack">
        <h2>Datenbank</h2>
        <form method="get" action="/public/index.php" class="stack">
            <input type="hidden" name="page" value="admin">
            <input type="hidden" name="download_db" value="1">
            <p class="sub">Lade regelmäßig eine Sicherung herunter und bewahre sie außerhalb des Servers auf.</p>
            <div class="actions">
                <button type="submit" class="btn btn-primary"<?= $dbExists ? '' : ' disabled' ?>><?= icon('download') ?>Datenbank herunterladen</button>
            </div>
        </form>
        <form method="post" action="<?= $adminUrl ?>" enctype="multipart/form-data" class="stack admin-part">
            <?= csrfField() ?>
            <div class="field">
                <label for="db_upload">Sicherung einspielen</label>
                <input type="file" id="db_upload" name="db_upload" accept=".db,.sqlite" aria-describedby="db-upload-hint" required>
                <p class="hint" id="db-upload-hint">Ersetzt alle Einsätze, das Personal und die Drohnen durch den Stand der Datei.</p>
            </div>
            <div class="actions">
                <button type="submit" class="btn"><?= icon('upload') ?>Datenbank hochladen</button>
            </div>
        </form>
        <?php if (!$dbExists): ?>
        <form method="post" action="<?= $adminUrl ?>" class="stack admin-part">
            <?= csrfField() ?>
            <p>Es gibt keine Datenbank. Lege eine neue an oder spiele eine Sicherung ein.</p>
            <div class="actions">
                <button type="submit" name="create_db" class="btn">Datenbank neu anlegen</button>
            </div>
        </form>
        <?php endif; ?>
    </section>

    <!-- Einstellungen -->
    <section class="card pad stack">
        <h2>Einstellungen</h2>
        <form method="post" action="<?= $adminUrl ?>" class="field">
            <?= csrfField() ?>
            <label for="einheit">Name der Einheit</label>
            <div class="admin-line">
                <input type="text" id="einheit" name="einheit" value="<?= htmlspecialchars($config['navigation_title'] ?? '') ?>" aria-describedby="einheit-hint" required>
                <button type="submit" name="update_unit" class="btn">Name speichern</button>
            </div>
            <p class="hint" id="einheit-hint">Steht in der Navigation und bei der Anmeldung.</p>
        </form>
        <form method="post" action="<?= $adminUrl ?>" class="field admin-part">
            <?= csrfField() ?>
            <label for="admin_passwort">Neues Admin-Passwort</label>
            <div class="admin-line">
                <input type="password" id="admin_passwort" name="admin_passwort" autocomplete="new-password" aria-describedby="admin-passwort-hint" required>
                <button type="submit" name="update_password" class="btn">Passwort speichern</button>
            </div>
            <p class="hint" id="admin-passwort-hint">Wer sich damit anmeldet, sieht auch Einsatzliste, Personal, Drohnen und diese Verwaltung.</p>
        </form>
    </section>

    <!-- Verbindung zum Flug- und Dienstbuch -->
    <section class="card pad stack">
        <h2>Verbindung zum Flug- und Dienstbuch</h2>
        <p class="sub">Personal, Drohnen und Flugstandorte kommen dann aus dem Flug- und Dienstbuch, Flüge werden dorthin übertragen. Ohne Verbindung pflegst du Personal und Drohnen hier.</p>
        <?php if ($dashboardApiTokenSet): ?>
            <p><span class="state <?= $dashboardApiConnected ? 'state-ok' : 'state-stop' ?>"><?= $dashboardApiConnected ? 'Adresse und Token sind gespeichert' : 'Token gespeichert, Adresse fehlt' ?></span></p>
        <?php endif; ?>
        <form method="post" action="<?= $adminUrl ?>" id="dashboard-api-form" class="stack">
            <?= csrfField() ?>
            <div class="field">
                <label for="dashboard_api_url">Adresse</label>
                <input type="url" id="dashboard_api_url" name="dashboard_api_url" value="<?= htmlspecialchars($dashboardApiUrl) ?>" placeholder="https://mein-server.de/flug-dienstbuch">
            </div>
            <div class="field">
                <label for="dashboard_api_token">API-Token</label>
                <div class="admin-line">
                    <input type="password" id="dashboard_api_token" name="dashboard_api_token" autocomplete="off"<?= $dashboardApiTokenSet ? $savedKey : '' ?> aria-describedby="dashboard-token-hint">
                    <button type="button" id="dashboard-api-token-toggle" class="btn" aria-label="Token anzeigen">Anzeigen</button>
                </div>
                <p class="hint" id="dashboard-token-hint"><?= $dashboardApiTokenSet ? 'Ein Token ist gespeichert. Leer lassen, um ihn zu behalten.' : 'Du erstellst ihn im Flug- und Dienstbuch unter Verwaltung, API-Tokens.' ?></p>
            </div>
            <div class="actions">
                <button type="submit" name="save_dashboard_api" class="btn btn-primary">Verbindung speichern</button>
                <button type="button" id="dashboard-api-test-btn" class="btn">Verbindung testen</button>
            </div>
            <div id="dashboard-api-status" class="note" role="status" style="display: none;"></div>
        </form>
    </section>

    <!-- UAV-BOS -->
    <section class="card pad stack" id="uavbos">
        <h2>Verbindung zu UAV-BOS</h2>
        <p class="sub">Ordnet einem Einsatz eine Mission zu, trägt Flughöhen ins Protokoll ein und ergänzt das PDF um Drohnen, Flugbücher und Flugroute.</p>
        <form method="post" action="<?= $adminUrl ?>" id="uavbos-api-form" class="stack">
            <?= csrfField() ?>
            <label class="check">
                <input type="checkbox" name="uavbos_enabled" value="1"<?= $uavBosSwitchedOn ? ' checked' : '' ?>>
                Verbindung verwenden
            </label>
            <div class="field">
                <label for="uavbos_api_url">Adresse</label>
                <input type="url" id="uavbos_api_url" name="uavbos_api_url" value="<?= htmlspecialchars($uavBosUrl) ?>" placeholder="https://customer-api.beta.uav-bos.de">
            </div>
            <div class="field">
                <label for="uavbos_api_token">API-Key</label>
                <input type="password" id="uavbos_api_token" name="uavbos_api_token" autocomplete="off"<?= $uavBosTokenSet ? $savedKey : '' ?> aria-describedby="uavbos-token-hint">
                <p class="hint" id="uavbos-token-hint"><?= $uavBosTokenSet ? 'Ein Key ist gespeichert. Leer lassen, um ihn zu behalten.' : 'Nötige Rechte: missions:read, missions:export, devices:read, telemetry:read, flightbooks:read. Mit missions:write wird die Mission beim Abschluss des Einsatzes beendet.' ?></p>
            </div>
            <div class="field">
                <label for="locationiq_api_key">LocationIQ-Key für die Karte im PDF (optional)</label>
                <input type="password" id="locationiq_api_key" name="locationiq_api_key" autocomplete="off"<?= $locationIqSet ? $savedKey : '' ?> aria-describedby="locationiq-hint">
                <p class="hint" id="locationiq-hint"><?= $locationIqSet ? 'Ein Key ist gespeichert. Leer lassen, um ihn zu behalten.' : 'Ohne Key enthält das PDF keine Karte. Mit Key ruft die App den Kartenausschnitt bei LocationIQ ab, die Flugwege selbst werden nicht übertragen.' ?></p>
            </div>
            <div class="actions">
                <button type="submit" name="save_uavbos_api" class="btn">Verbindung speichern</button>
                <button type="button" id="uavbos-api-test-btn" class="btn">Verbindung testen</button>
            </div>
            <div id="uavbos-api-status" class="note" role="status" style="display: none;"></div>
        </form>
        <?php if (UavBosApiService::isEnabled() && !DashboardApiService::isApiEnabled() && $localDrones):
            $uavBosDrones = [];
            $uavBosDroneError = null;
            try {
                $uavBosDrones = UavBosApiService::getDrones();
            } catch (\Throwable $e) {
                $uavBosDroneError = $e->getMessage();
            }
        ?>
        <h3>Drohnen zuordnen</h3>
        <?php if ($uavBosDroneError !== null): ?>
            <p class="note note-stop">Die Drohnen konnten nicht aus UAV-BOS geladen werden: <?= htmlspecialchars($uavBosDroneError) ?></p>
        <?php else: ?>
        <p class="hint">Zugeordnete Drohnen zeigen im laufenden Einsatz ihre Flughöhe an.</p>
        <form method="post" action="<?= $adminUrl ?>" class="stack">
            <?= csrfField() ?>
            <?php foreach ($localDrones as $drone): $known = false; ?>
            <div class="field">
                <label for="uavbos-drone-<?= (int)$drone['id'] ?>"><?= htmlspecialchars($drone['name']) ?></label>
                <select id="uavbos-drone-<?= (int)$drone['id'] ?>" name="uavbos_drone_map[<?= (int)$drone['id'] ?>]">
                    <option value="">Nicht zugeordnet</option>
                    <?php foreach ($uavBosDrones as $device):
                        $selected = !empty($device['id']) && $device['id'] === $drone['uavbos_device_id'];
                        $known = $known || $selected;
                        $label = trim((string)($device['display_name'] ?? $device['name'] ?? '')) ?: 'Unbenannte Drohne';
                    ?>
                    <option value="<?= htmlspecialchars((string)($device['id'] ?? '')) ?>"<?= $selected ? ' selected' : '' ?>><?= htmlspecialchars($label . (empty($device['serial_number']) ? '' : ', ' . $device['serial_number'])) ?></option>
                    <?php endforeach; ?>
                    <?php if (!$known && !empty($drone['uavbos_device_id'])): ?>
                    <option value="<?= htmlspecialchars($drone['uavbos_device_id']) ?>" selected>Zugeordnet, aber zurzeit nicht in UAV-BOS</option>
                    <?php endif; ?>
                </select>
            </div>
            <?php endforeach; ?>
            <div><button type="submit" name="save_uavbos_drone_mappings" class="btn">Zuordnung speichern</button></div>
        </form>
        <?php endif; endif; ?>
    </section>

    <!-- Live streams -->
    <section class="card pad stack" id="flugzeit">
        <h2>Flugzeit-Kalkulation</h2>
        <p class="sub">Das Programm „Drohnen Flugzeit Kalkulation“ rechnet, wann eine Drohne umkehren muss. Mit dem Token zeigt es Hinweise im laufenden Einsatz und auf dem Lagemonitor, schreibt auf Wunsch ins Protokoll und liest, welcher Akku beim Start eingetragen wurde.</p>
        <?php
        $newFlightTimeToken = (string)($_SESSION['flight_time_token'] ?? '');
        unset($_SESSION['flight_time_token']);
        if ($newFlightTimeToken !== ''): ?>
        <div class="field">
            <label for="flight-time-token">Neues Token</label>
            <input type="text" id="flight-time-token" value="<?= htmlspecialchars($newFlightTimeToken) ?>" readonly onfocus="this.select()">
            <p class="hint">Trage es jetzt in der Flugzeit-Kalkulation unter „Einstellungen“ ein. Es wird nur dieses eine Mal angezeigt.</p>
        </div>
        <?php endif; ?>
        <form method="post" action="<?= $adminUrl ?>" class="actions">
            <?= csrfField() ?>
            <button type="submit" name="create_flight_time_token" class="btn"<?= FlightTimeService::isEnabled() ? ' onclick="return confirm(\'Das bisherige Token gilt dann nicht mehr. Neues Token erzeugen?\')"' : '' ?>><?= FlightTimeService::isEnabled() ? 'Neues Token erzeugen' : 'Token erzeugen' ?></button>
            <?php if (FlightTimeService::isEnabled()): ?><button type="submit" name="delete_flight_time_token" class="btn">Schnittstelle abschalten</button><?php endif; ?>
        </form>
    </section>

    <section class="card pad stack" id="streams">
        <h2>Livestreams</h2>
        <p class="sub">Feste Links stehen in jedem laufenden Einsatz und im Lagemonitor. Weitere Links kannst du im Einsatz selbst hinzufügen.</p>
        <?php if ($streamError !== null): ?><p class="note note-stop" role="alert"><?= htmlspecialchars($streamError) ?></p><?php endif; ?>
        <?php foreach ((new Stream())->getForEinsatz(null) as $stream): ?>
        <form method="post" action="<?= $adminUrl ?>" class="admin-stream" onsubmit="return confirm('Diesen Stream aus allen Einsätzen entfernen?');">
            <?= csrfField() ?>
            <div><strong><?= htmlspecialchars($stream['name']) ?></strong><span class="hint"><?= htmlspecialchars($stream['url']) ?></span></div>
            <button type="submit" name="delete_stream" value="<?= $stream['id'] ?>" class="btn btn-small btn-danger" aria-label="Stream <?= htmlspecialchars($stream['name']) ?> entfernen">Entfernen</button>
        </form>
        <?php endforeach; ?>
        <form method="post" action="<?= $adminUrl ?>#streams" class="stack">
            <?= csrfField() ?>
            <div class="field">
                <label for="stream_name">Name</label>
                <input type="text" id="stream_name" name="stream_name" maxlength="60" placeholder="z. B. Matrice 30T" autocomplete="off" value="<?= $streamError !== null ? htmlspecialchars((string)($_POST['stream_name'] ?? '')) : '' ?>" required>
            </div>
            <div class="field">
                <label for="stream_url">Freigabe-Link oder iframe-Code</label>
                <input type="text" id="stream_url" name="stream_url" placeholder="https://beta.uav-bos.de/embed/…" autocomplete="off" aria-describedby="stream-hint" value="<?= $streamError !== null ? htmlspecialchars((string)($_POST['stream_url'] ?? '')) : '' ?>" required>
                <p class="hint" id="stream-hint">Zum Beispiel ein Freigabe-Link aus UAV-BOS. Die andere Seite muss das Einbetten erlauben.</p>
            </div>
            <div><button type="submit" name="add_stream" class="btn">Stream hinzufügen</button></div>
        </form>
    </section>

    <!-- Logo -->
    <section class="card pad stack">
        <h2>Logo</h2>
        <?php if ($hasStoredLogo): ?>
        <div class="logo-preview">
            <img src="<?= htmlspecialchars(getLogoUrl()) ?>" alt="Aktuelles Logo">
        </div>
        <?php else: ?>
        <p class="sub">Noch kein Logo vorhanden. Es erscheint in der Navigation und bei der Anmeldung.</p>
        <?php endif; ?>
        <form method="post" action="<?= $adminUrl ?>" enctype="multipart/form-data" class="stack">
            <?= csrfField() ?>
            <div class="field">
                <label for="logo"><?= $hasStoredLogo ? 'Neues Logo' : 'Logo wählen' ?></label>
                <input type="file" id="logo" name="logo" accept="image/jpeg,image/jpg,image/png,image/gif,image/svg+xml,image/webp" aria-describedby="logo-hint" required>
                <p class="hint" id="logo-hint">JPEG, PNG, GIF, SVG oder WebP</p>
            </div>
            <div class="actions">
                <button type="submit" class="btn">Logo hochladen</button>
                <?php if ($hasStoredLogo): ?>
                <button type="submit" form="logo-delete-form" name="delete_logo" value="1" class="btn btn-danger">Logo löschen</button>
                <?php endif; ?>
            </div>
        </form>
        <?php if ($hasStoredLogo): // Own form: a file chosen above must not be uploaded instead ?>
        <form method="post" action="<?= $adminUrl ?>" id="logo-delete-form" onsubmit="return confirm('Logo wirklich löschen?');" hidden>
            <?= csrfField() ?>
        </form>
        <?php endif; ?>
    </section>

    <!-- Bibliotheken -->
    <section class="card pad stack">
        <h2>Bibliotheken</h2>
        <p class="sub">dompdf erstellt die PDF-Protokolle, phpqrcode die QR-Codes. Installiere sie neu, wenn eines davon nicht funktioniert.</p>
        <form method="post" action="<?= $adminUrl ?>" id="libReinstallForm" class="stack">
            <?= csrfField() ?>
            <div>
                <?php foreach (getAllLibraries() as $key => $lib): $installed = file_exists($lib['path']); ?>
                <label class="check">
                    <input type="checkbox" name="lib_<?= $key ?>" value="1" checked>
                    <span><?= htmlspecialchars($lib['name']) ?></span>
                    <span class="state <?= $installed ? 'state-ok' : 'state-stop' ?>"><?= $installed ? 'Installiert' : 'Fehlt' ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <div class="actions">
                <button type="submit" name="reinstall_libs" id="reinstallLibsBtn" class="btn">Ausgewählte neu installieren</button>
            </div>
            <div id="reinstallStatus" class="stack" role="status" style="display: none;"></div>
        </form>
    </section>

    <!-- Updates -->
    <section class="card pad stack">
        <h2>Updates</h2>
        <p class="sub">Installiert ist Version <?= htmlspecialchars(APP_VERSION) ?>. Das Update-Tool sucht neue Versionen und installiert sie.</p>
        <form method="post" action="<?= $adminUrl ?>" class="stack">
            <?= csrfField() ?>
            <label class="check">
                <input type="checkbox" name="beta_updates" value="1" aria-describedby="beta-hint"<?= !empty($config['beta_updates']) ? ' checked' : '' ?>>
                Auch Beta-Versionen anbieten
            </label>
            <p class="hint" id="beta-hint">Betas enthalten neue Funktionen früher, können aber Fehler haben. Lade vor jedem Beta-Update die Datenbank herunter. Ohne Haken bekommst du nur fertige Versionen.</p>
            <div><button type="submit" name="save_beta_updates" class="btn">Auswahl speichern</button></div>
        </form>
        <div class="actions">
            <a href="/updater/updater_page.php" class="btn">Update-Tool öffnen</a>
            <a href="/public/index.php?page=changelog" class="btn">Changelog ansehen</a>
        </div>
    </section>
</div>

<!-- Gefahrenbereich -->
<section class="card pad stack admin-danger">
    <h2>Gefahrenbereich</h2>
    <form method="post" action="<?= $adminUrl ?>" class="stack" onsubmit="return confirm('Wirklich alle Einsätze löschen? Das lässt sich nicht rückgängig machen.');">
        <?= csrfField() ?>
        <p>Löscht alle Einsätze mit ihren Protokollen. Personal und Drohnen bleiben erhalten. Lade vorher eine Sicherung herunter.</p>
        <div class="actions">
            <button type="submit" name="delete_all_einsaetze" class="btn btn-danger">Alle Einsätze löschen</button>
        </div>
    </form>
</section>
</main>
<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    // Token: show or hide what was typed
    const tokenInput = document.getElementById('dashboard_api_token');
    const tokenToggle = document.getElementById('dashboard-api-token-toggle');
    tokenToggle.addEventListener('click', function() {
        const show = tokenInput.type === 'password';
        tokenInput.type = show ? 'text' : 'password';
        tokenToggle.textContent = show ? 'Verbergen' : 'Anzeigen';
        tokenToggle.setAttribute('aria-label', show ? 'Token verbergen' : 'Token anzeigen');
    });

    // Test a connection with the values in the form, without saving them
    function setUpConnectionTest(name, fields) {
        const button = document.getElementById(name + '-api-test-btn');
        const form = document.getElementById(name + '-api-form');
        const status = document.getElementById(name + '-api-status');

        function showStatus(text, state) {
            status.style.display = 'block';
            status.className = 'note' + (state ? ' note-' + state : '');
            status.textContent = text;
        }

        button.addEventListener('click', function() {
            button.disabled = true;
            showStatus('Prüfe Verbindung…');
            const formData = new FormData();
            formData.append('ajax', `test_${name}_api`);
            formData.append('csrf_token', form.querySelector('[name=csrf_token]').value);
            fields.forEach(id => formData.append(id, document.getElementById(id).value.trim()));
            fetch('/public/index.php?page=admin', {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(r => r.text().then(text => {
                try {
                    return JSON.parse(text);
                } catch (e) {
                    throw new Error(text ? text.replace(/<[^>]+>/g, ' ').trim().slice(0, 300) : 'HTTP ' + r.status);
                }
            }))
            .then(data => {
                if (data.success) {
                    showStatus(data.message || 'Verbindung erfolgreich.', 'ok');
                } else {
                    showStatus(data.error || 'Der Server hat keinen Grund genannt. Prüfe Adresse und Schlüssel.', 'stop');
                }
            })
            .catch(error => showStatus('Der Test hat nicht geklappt: ' + error.message, 'stop'))
            .finally(() => { button.disabled = false; });
        });
    }
    setUpConnectionTest('dashboard', ['dashboard_api_url', 'dashboard_api_token']);
    setUpConnectionTest('uavbos', ['uavbos_api_url', 'uavbos_api_token']);

    // Reinstall libraries
    const libForm = document.getElementById('libReinstallForm');
    const libBtn = document.getElementById('reinstallLibsBtn');
    const libStatus = document.getElementById('reinstallStatus');
    const libNote = (text, state) => '<p class="note' + (state ? ' note-' + state : '') + '">' + escapeHtml(text) + '</p>';

    libForm.addEventListener('submit', function(e) {
        e.preventDefault();
        libStatus.style.display = '';
        if (!libForm.querySelector('input[type="checkbox"]:checked')) {
            libStatus.innerHTML = libNote('Wähle mindestens eine Bibliothek.', 'stop');
            return;
        }

        libBtn.disabled = true;
        libStatus.innerHTML = libNote('Die Bibliotheken werden heruntergeladen. Das kann einige Minuten dauern.');

        const formData = new FormData(libForm);
        formData.append('ajax', '1');
        formData.append('reinstall_libs', '1');

        fetch('/public/index.php?page=admin', {
            method: 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(response => {
            const contentType = response.headers.get('content-type') || '';
            if (!contentType.includes('application/json')) {
                return response.text().then(text => {
                    throw new Error('Unerwartete Antwort vom Server: ' + text.substring(0, 200));
                });
            }
            return response.json();
        })
        .then(data => {
            const results = Object.entries(data.results || {});
            let html = data.error ? libNote(data.error, 'stop') : '';
            results.forEach(([lib, result]) => {
                html += result.success
                    ? libNote(lib + ' ist installiert.', 'ok')
                    : libNote(lib + ': ' + (result.error || 'Die Installation hat nicht geklappt.'), 'stop');
            });
            if (!data.error && results.length > 0 && results.every(([, result]) => result.success)) {
                html += libNote('Fertig. Die Seite wird neu geladen.', 'ok');
                setTimeout(() => window.location.reload(), 2000);
            }
            libStatus.innerHTML = html;
        })
        .catch(error => {
            libStatus.innerHTML = libNote('Die Installation hat nicht geklappt: ' + error.message, 'stop');
        })
        .finally(() => { libBtn.disabled = false; });
    });
});
</script>
</body>
</html>
