<?php
// Setup is only available until the app is configured
if (file_exists(dirname(__DIR__, 2) . '/config/config.php')) {
    header('Location: /public/index.php?page=login');
    exit;
}

/**
 * Check which required libraries are missing
 *
 * @return array Array of missing libraries with their download information
 */
function checkLibraries() {
        $libs = [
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
        
        $missing = [];
        foreach ($libs as $key => $lib) {
            if (!file_exists($lib['path'])) {
                $missing[$key] = $lib;
            }
        }
        
        return $missing;
    }
    
/**
 * Get manual installation instructions for a library
 *
 * @param array $libInfo Library information array
 * @return array Manual installation instructions with title and steps
 */
    function getManualInstallInstructions($libInfo) {
        $libDir = dirname(__DIR__, 2) . '/lib';
        $instructions = [];
        
        if ($libInfo['name'] === 'dompdf') {
            $instructions = [
                'title' => 'dompdf manuell installieren',
                'steps' => [
                    '1. Erstelle das Verzeichnis: mkdir -p ' . $libDir . '/dompdf',
                    '2. Lade dompdf herunter:',
                    '   wget https://github.com/dompdf/dompdf/releases/download/v3.1.4/dompdf-3.1.4.zip',
                    '   ODER: curl -L -o dompdf.zip https://github.com/dompdf/dompdf/releases/download/v3.1.4/dompdf-3.1.4.zip',
                    '3. Entpacke die ZIP-Datei:',
                    '   unzip dompdf-3.1.4.zip -d ' . $libDir . '/dompdf_temp',
                    '4. Finde das dompdf-Verzeichnis im entpackten Inhalt und verschiebe es:',
                    '   mv ' . $libDir . '/dompdf_temp/dompdf-3.1.4/* ' . $libDir . '/dompdf/',
                    '   ODER falls die Dateien direkt im ZIP sind:',
                    '   mv ' . $libDir . '/dompdf_temp/* ' . $libDir . '/dompdf/',
                    '5. Aufräumen:',
                    '   rm -rf ' . $libDir . '/dompdf_temp dompdf-3.1.4.zip',
                    '6. Überprüfe, dass die Datei existiert:',
                    '   ls -la ' . $libDir . '/dompdf/autoload.inc.php'
                ]
            ];
        } elseif ($libInfo['name'] === 'phpqrcode') {
            $instructions = [
                'title' => 'phpqrcode manuell installieren',
                'steps' => [
                    '1. Erstelle das Verzeichnis: mkdir -p ' . $libDir . '/phpqrcode',
                    '2. Lade phpqrcode herunter:',
                    '   wget https://github.com/t0k4rt/phpqrcode/archive/refs/heads/master.zip',
                    '   ODER: curl -L -o phpqrcode.zip https://github.com/t0k4rt/phpqrcode/archive/refs/heads/master.zip',
                    '3. Entpacke die ZIP-Datei:',
                    '   unzip master.zip -d ' . $libDir . '/phpqrcode_temp',
                    '4. Finde das phpqrcode-Verzeichnis im entpackten Inhalt und verschiebe es:',
                    '   mv ' . $libDir . '/phpqrcode_temp/phpqrcode-master/* ' . $libDir . '/phpqrcode/',
                    '5. Aufräumen:',
                    '   rm -rf ' . $libDir . '/phpqrcode_temp master.zip',
                    '6. Überprüfe, dass die Datei existiert:',
                    '   ls -la ' . $libDir . '/phpqrcode/qrlib.php'
                ]
            ];
        }
        
        return $instructions;
    }
    
/**
 * Download and extract a library from its URL
 *
 * @param array $libInfo Library information array with URL and name
 * @param string $libDir Directory where library should be installed
 * @return array Result array with success status and optional error message
 */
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
            dirname(__DIR__, 2) . '/cacert.pem', // Local certificate bundle
            ini_get('curl.cainfo'), // PHP ini setting
            ini_get('openssl.cafile'), // OpenSSL CA file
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
                $manualInstructions = getManualInstallInstructions($libInfo);
                return [
                    'success' => false, 
                    'error' => 'ZipArchive ist nicht verfügbar und unzip-Befehl wurde nicht gefunden. ' .
                               'Bitte installiere entweder die PHP Zip Extension oder unzip. ' .
                               'Alternativ kannst du die Bibliotheken manuell installieren.',
                    'manual_instructions' => $manualInstructions
                ];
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

// utils.php is already loaded by index.php; use full path for when setup runs standalone (e.g. POST handlers)
if (!function_exists('getVersionedAsset')) {
    require_once dirname(__DIR__, 2) . '/utils.php';
}
    
/**
 * Recursively remove a directory and its contents
 *
 * @param string $dir Directory path to remove
 * @return void
 */
    function rmdir_recursive($dir) {
        if (!is_dir($dir)) return;
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? rmdir_recursive($path) : unlink($path);
        }
        rmdir($dir);
    }
    
/**
 * Recursively find the library path within extracted files
 *
 * @param string $dir Directory to search in
 * @param string $libName Name of the library to find
 * @return string|null Path to library directory or null if not found
 */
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

$isAjaxRequest = ($_SERVER['REQUEST_METHOD'] === 'POST' && 
                 (!empty($_POST['ajax']) || 
                  (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')));
$isDownloadRequest = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['download_libs']));

if ($isAjaxRequest && $isDownloadRequest) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8', true);
        header('Cache-Control: no-cache, must-revalidate', true);
        header('X-Content-Type-Options: nosniff', true);
        header_remove('Location');
    }
    ob_start();
    
    error_reporting(E_ALL);
    ini_set('display_errors', 0);
    ini_set('log_errors', 1);
    
    register_shutdown_function(function() {
        $error = error_get_last();
        if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
            if (!empty($_POST['ajax'])) {
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'results' => [],
                    'remaining' => [],
                    'error' => 'Fatal error: ' . $error['message'] . ' in ' . $error['file'] . ' on line ' . $error['line']
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }
    });
    
    try {
        $missingLibs = checkLibraries();
        $libDir = dirname(__DIR__, 2) . '/lib';
        $results = [];
        
        foreach ($missingLibs as $key => $lib) {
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
            header('Cache-Control: no-cache, must-revalidate');
            header('X-Content-Type-Options: nosniff');
        }
        
        $response = [
            'results' => $results,
            'remaining' => checkLibraries()
        ];
        
        if (!empty($output) && trim($output) !== '') {
            $response['debug_output'] = substr($output, 0, 500); // Limit debug output
        }
        
        $json = json_encode($response, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $json = json_encode([
                'results' => [],
                'remaining' => [],
                'error' => 'JSON encoding failed: ' . json_last_error_msg(),
                'debug_output' => substr($output, 0, 500)
            ], JSON_UNESCAPED_UNICODE);
        }
        
        echo $json;
        exit;
    } catch (Throwable $e) {
        $output = ob_get_clean();
        
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-cache, must-revalidate');
            header('X-Content-Type-Options: nosniff');
        }
        
        $response = [
            'results' => [],
            'remaining' => [],
            'error' => 'Ein Fehler ist aufgetreten: ' . $e->getMessage(),
            'error_type' => get_class($e),
            'error_file' => $e->getFile(),
            'error_line' => $e->getLine()
        ];
        
        if (!empty($output)) {
            $response['debug_output'] = substr($output, 0, 500);
        }
        
        echo json_encode($response, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if ($isDownloadRequest && !$isAjaxRequest) {
    if (ob_get_level() == 0) {
        ob_start();
    } else {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        ob_start();
    }
    
    try {
        $missingLibs = checkLibraries();
        $libDir = dirname(__DIR__, 2) . '/lib';
        $results = [];
        
        foreach ($missingLibs as $key => $lib) {
            if (isset($_POST['lib_' . $key]) && $_POST['lib_' . $key] === '1') {
                $result = downloadLibrary($lib, $libDir);
                $results[$key] = $result;
            }
        }
        
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            header("Location: /public/index.php?page=setup");
        }
        exit;
    } catch (Throwable $e) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            header("Location: /public/index.php?page=setup&error=" . urlencode($e->getMessage()));
        }
        exit;
    }
}

$configPath = dirname(__DIR__, 2) . '/config/config.php';

if (file_exists($configPath) && !isset($_POST['download_libs']) && !headers_sent()) {
    header("Location: /public/index.php?page=login");
    exit;
}

$isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';

$suggestedPaths = [];

if ($isWindows) {
    $suggestedPaths = [
        'C:/data/einsatzbuch.db' => 'C:/data/einsatzbuch.db - Empfohlen',
        'einsatzbuch.db' => '(einsatzbuch.db) - Weniger sicher',
        'D:/apps/einsatzbuch.db' => 'D:/apps/einsatzbuch.db',
        '../data/einsatzbuch.db' => '../data/einsatzbuch.db - Relativ',
        'C:/ProgramData/einsatzbuch.db' => 'C:/ProgramData/einsatzbuch.db',
    ];
} else {
    $user = get_current_user();
    $suggestedPaths = [
        '/var/data/einsatzbuch.db' => '/var/data/einsatzbuch.db - Empfohlen',
        'einsatzbuch.db' => '(einsatzbuch.db) - Weniger sicher',
        '/home/' . $user . '/data/einsatzbuch.db' => '/home/' . $user . '/data/einsatzbuch.db',
        '../data/einsatzbuch.db' => '../data/einsatzbuch.db - Relativ',
        '/opt/data/einsatzbuch.db' => '/opt/data/einsatzbuch.db',
    ];
}

/**
 * Generate a random token
 *
 * @param int $length Length of token in characters
 * @return string Hexadecimal token string
 */
function generateToken($length = 16) {
    return bin2hex(random_bytes($length / 2));
}

/**
 * Generate a random IV for encryption
 *
 * @param int $length Length of IV in bytes
 * @return string Hexadecimal string representation of IV
 */
function generateIV($length = 16) {
    return bin2hex(random_bytes($length));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_config'])) {
    $tokenName = 'dg_' . preg_replace('/[^a-z0-9]/i', '', $_POST['ort']) . '_tagebuch_token';
    $navigationTitle = trim($_POST['einheit']) . ' ' . trim($_POST['ort']);
    $iv = substr(generateIV(), 0, 16);
    $passwordHash = \App\Services\AuthService::hashPassword($_POST['passwort']);
    $adminPasswordHash = \App\Services\AuthService::hashPassword($_POST['admin_passwort']);
    $readToken = generateToken(16);

    $logo_path = '';
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $extension = getLogoExtension($_FILES['logo']);
        
        if ($extension !== null) {
            $uploadDir = dirname(__DIR__, 2) . '/uploads/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }
            
            $fileName = 'logo_' . time() . '_' . uniqid() . '.' . $extension;
            $filePath = $uploadDir . $fileName;
            
            if (move_uploaded_file($_FILES['logo']['tmp_name'], $filePath)) {
                $logo_path = 'uploads/' . $fileName;
            }
        }
    }

    $database_path_dropdown = $_POST['database_path_dropdown'] ?? '';
    $database_path_custom = trim($_POST['database_path_custom'] ?? '');
    
    if ($database_path_dropdown === 'custom' && !empty($database_path_custom)) {
        $database_path = $database_path_custom;
    } elseif ($database_path_dropdown === 'custom' && empty($database_path_custom)) {
        $database_path = 'einsatzbuch.db';
    } elseif (!empty($database_path_dropdown)) {
        $database_path = $database_path_dropdown;
    } else {
        $database_path = 'einsatzbuch.db';
    }
    
    $database_path = trim($database_path);
    $database_path = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $database_path);

    $dashboard_api_url = trim($_POST['dashboard_api_url'] ?? '');
    $dashboard_api_token = trim($_POST['dashboard_api_token'] ?? '');
    if (!empty($dashboard_api_url)) {
        $dashboard_api_url = rtrim($dashboard_api_url, '/');
    }

    $configValues = [
        'token_name' => $tokenName,
        'navigation_title' => $navigationTitle,
        'encryption' => [
            'method' => 'aes-256-cbc',
            'iv' => $iv,
        ],
        'password_hash' => $passwordHash,
        'admin_password_hash' => $adminPasswordHash,
        'read_token' => $readToken,
        'database_path' => $database_path,
    ];
    if (!empty($logo_path)) {
        $configValues['logo_path'] = $logo_path;
    }
    if (!empty($dashboard_api_url)) {
        $configValues['dashboard_api_url'] = $dashboard_api_url;
        if (!empty($dashboard_api_token)) {
            $configValues['dashboard_api_token'] = $dashboard_api_token;
        }
        $configValues['dashboard_url'] = $dashboard_api_url;
    }
    $config = "<?php\nreturn " . var_export($configValues, true) . ";\n";

    $configDir = dirname(__DIR__, 2) . '/config';
    if (!is_dir($configDir)) {
        mkdir($configDir, 0755, true);
    }

    file_put_contents($configPath, $config);

    require_once dirname(__DIR__, 2) . '/db.php';

    // Notify install tracking webhook (fire-and-forget)
    require_once dirname(__DIR__, 2) . '/includes/version.php';
    require_once dirname(__DIR__, 2) . '/utils.php';
    sendInstallTrackingWebhook(GITHUB_REPO_NAME, (string) APP_VERSION);

    header("Location: /public/index.php?page=login");
    exit;
}

$missingLibraries = checkLibraries();
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Einrichtung - Einsatztagebuch</title>
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('css/setup.css') ?>">
    <script src="<?= getVersionedAsset('js/setup.js') ?>"></script>
</head>
<body>
<?php include dirname(__DIR__) . '/layouts/header.php'; ?>
<main class="solo">
    <div class="solo-box">
        <div>
            <h1>Einsatztagebuch einrichten</h1>
            <p class="sub">Das machst du einmal. Danach meldest du dich mit dem Passwort an.</p>
        </div>

        <?php if (isset($_GET['error'])): ?>
            <p class="error-message" role="alert">Die Bibliotheken konnten nicht installiert werden: <?= htmlspecialchars((string)$_GET['error']) ?></p>
        <?php endif; ?>

        <?php if (!empty($missingLibraries)): ?>
        <section class="card pad stack">
            <h2>Zuerst: Bibliotheken herunterladen</h2>
            <p class="sub">Die App braucht dompdf für PDF-Protokolle und phpqrcode für QR-Codes. Es fehlt noch:</p>
            <form method="post" id="libDownloadForm" class="stack">
                <div>
                    <?php foreach ($missingLibraries as $key => $lib): ?>
                    <label class="check">
                        <input type="checkbox" name="lib_<?= $key ?>" value="1" checked>
                        <span><?= htmlspecialchars($lib['name']) ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
                <button type="submit" name="download_libs" id="downloadLibsBtn" class="btn btn-primary">Bibliotheken herunterladen</button>
                <div id="downloadStatus" class="stack" role="status" style="display: none;"></div>
            </form>
        </section>
        <?php endif; ?>

        <form method="post" id="configForm" enctype="multipart/form-data" class="setup-form">
            <section class="card pad stack">
                <h2>Eure Einheit</h2>
                <div class="cols">
                    <div class="field">
                        <label for="einheit">Einheit</label>
                        <input type="text" id="einheit" name="einheit" placeholder="z. B. Drohnengruppe" required>
                    </div>
                    <div class="field">
                        <label for="ort">Ort</label>
                        <input type="text" id="ort" name="ort" placeholder="z. B. Musterstadt" required>
                    </div>
                </div>
                <p class="hint">Beides zusammen steht in der Navigation und bei der Anmeldung.</p>
                <div class="field">
                    <label for="logo">Logo (optional)</label>
                    <input type="file" id="logo" name="logo" accept="image/jpeg,image/jpg,image/png,image/gif,image/svg+xml,image/webp" aria-describedby="logo-hint">
                    <p class="hint" id="logo-hint">JPEG, PNG, GIF, SVG oder WebP, höchstens <?= htmlspecialchars(ini_get('upload_max_filesize')) ?>B</p>
                </div>
            </section>

            <section class="card pad stack">
                <h2>Passwörter</h2>
                <div class="field">
                    <label for="passwort">Anmelde-Passwort</label>
                    <input type="password" id="passwort" name="passwort" autocomplete="new-password" aria-describedby="passwort-hint" required>
                    <p class="hint" id="passwort-hint">Ein gemeinsames Passwort für alle, die Einsätze dokumentieren.</p>
                </div>
                <div class="field">
                    <label for="admin_passwort">Admin-Passwort</label>
                    <input type="password" id="admin_passwort" name="admin_passwort" autocomplete="new-password" aria-describedby="admin-passwort-hint" required>
                    <p class="hint" id="admin-passwort-hint">Wer sich damit anmeldet, sieht auch Einsatzliste, Personal, Drohnen und die Verwaltung. Nimm ein anderes als oben.</p>
                </div>
            </section>

            <section class="card pad stack">
                <h2>Datenbank</h2>
                <div class="field">
                    <label for="database_path_dropdown">Speicherort</label>
                    <select name="database_path_dropdown" id="database_path_dropdown" aria-describedby="database-path-hint" required>
                        <?php foreach ($suggestedPaths as $path => $label): ?>
                            <option value="<?= htmlspecialchars($path) ?>"><?= htmlspecialchars($label) ?></option>
                        <?php endforeach; ?>
                        <option value="custom">Eigener Pfad</option>
                    </select>
                </div>
                <div class="field" id="database_path_custom_field">
                    <label for="database_path_custom">Eigener Pfad</label>
                    <input type="text" name="database_path_custom" id="database_path_custom" placeholder="<?= $isWindows ? 'C:/data/einsatzbuch.db' : '/var/data/einsatzbuch.db' ?>">
                </div>
                <p class="hint" id="database-path-hint">Am sichersten liegt die Datenbank außerhalb des Web-Verzeichnisses. Pfade ohne <?= $isWindows ? 'Laufwerk' : 'führenden Schrägstrich' ?> gelten ab dem Ordner der App. Erkanntes Betriebssystem: <?= $isWindows ? 'Windows' : 'Linux/Unix' ?>.</p>
            </section>

            <section class="card pad stack">
                <h2>Verbindung zum Flug- und Dienstbuch (optional)</h2>
                <p class="sub">Personal, Drohnen und Flugstandorte kommen dann aus dem Flug- und Dienstbuch, Flüge werden dorthin übertragen. Du kannst das auch später in der Verwaltung eintragen.</p>
                <div class="field">
                    <label for="setup_dashboard_api_url">Adresse</label>
                    <input type="url" name="dashboard_api_url" id="setup_dashboard_api_url" placeholder="https://mein-server.de/flug-dienstbuch">
                </div>
                <div class="field">
                    <label for="setup_dashboard_api_token">API-Token</label>
                    <input type="password" name="dashboard_api_token" id="setup_dashboard_api_token" autocomplete="off" aria-describedby="token-hint">
                    <p class="hint" id="token-hint">Du erstellst ihn im Flug- und Dienstbuch unter Verwaltung, API-Tokens.</p>
                </div>
            </section>

            <?php if (!empty($missingLibraries)): ?>
            <p class="note note-air">Lade zuerst oben die fehlenden Bibliotheken herunter.</p>
            <?php endif; ?>
            <button type="submit" name="submit_config" id="submitConfigBtn" class="btn btn-primary btn-big"<?= !empty($missingLibraries) ? ' disabled' : '' ?>>App einrichten</button>
        </form>
    </div>
</main>
<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
</body>
</html>
