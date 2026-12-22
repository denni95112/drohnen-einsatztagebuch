<?php
// Get base directory and normalize path
$baseDir = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
require_once $baseDir . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'error_reporting.php';
require_once $baseDir . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'security_headers.php';
require_once $baseDir . DIRECTORY_SEPARATOR . 'auth.php';
requireAdminAuth();

$config = include $baseDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';
if (isset($config['timezone'])) {
    date_default_timezone_set($config['timezone']);
}

require_once $baseDir . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'utils.php';
require_once $baseDir . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'version.php';
require_once $baseDir . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'csrf.php';

// Calculate base path for assets (CSS/JS in public/ so it works with any document root)
$basePath = '../public/';

// Load updater class
require_once __DIR__ . '/updater.php';

$projectRoot = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
$updater = new Updater($projectRoot);

// Get current version info
$currentVersion = APP_VERSION;
$updateInfo = null;
$error = null;

// Check requirements
$requirements = $updater->checkRequirements();
$requirementsError = null;
if (!$requirements['available']) {
    $requirementsError = $updater->getRequirementErrorMessage($requirements['missing']);
}

// Try to check for updates on page load (non-blocking)
try {
    $updateInfo = $updater->checkForUpdates();
} catch (Exception $e) {
    $error = $e->getMessage();
}

?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Update-Tool - Einsatztagebuch</title>
    <?php include $baseDir . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'layouts' . DIRECTORY_SEPARATOR . 'head.php'; ?>
    <link rel="stylesheet" href="updater.css?v=<?php echo APP_VERSION; ?>">
</head>
<body>
    <?php include $baseDir . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'layouts' . DIRECTORY_SEPARATOR . 'header.php'; ?>
    <main>
        <div class="page-title">
            <div>
                <h1>Update-Tool</h1>
                <p class="sub">Installiert ist Version <?php echo htmlspecialchars($currentVersion, ENT_QUOTES, 'UTF-8'); ?>.</p>
            </div>
            <button type="button" id="check-updates-btn" class="btn">Auf Updates prüfen</button>
        </div>

        <div id="error-message-container" class="error-message" role="alert" style="display: none;"></div>
        <div id="success-message-container" class="success-message" role="status" style="display: none;"></div>

        <?php if ($requirementsError): ?>
            <section class="card pad stack">
                <h2>Updates sind noch nicht möglich</h2>
                <p>Eine PHP-Erweiterung fehlt. Installiere sie zuerst und lade diese Seite dann neu.</p>
                <pre class="requirements" tabindex="0"><?php echo htmlspecialchars($requirementsError, ENT_QUOTES, 'UTF-8'); ?></pre>
            </section>
        <?php endif; ?>

        <section id="update-available-section" class="card pad stack" style="display: none;">
            <div>
                <h2>Version <span id="new-version-badge">?</span> ist verfügbar</h2>
                <p class="sub">Du nutzt Version <?php echo htmlspecialchars($currentVersion, ENT_QUOTES, 'UTF-8'); ?>.</p>
            </div>
            <div id="release-notes" class="release-notes" tabindex="0" role="region" aria-label="Änderungen in dieser Version" style="display: none;"></div>
            <div class="actions">
                <button type="button" id="update-now-btn" class="btn btn-primary btn-big">Jetzt aktualisieren</button>
                <a id="release-url" href="#" target="_blank" rel="noopener noreferrer" class="btn" style="display: none;">Release auf GitHub ansehen</a>
            </div>
        </section>

        <div id="no-update-section" class="note note-ok" role="status" style="display: none;">Du nutzt die neueste Version.</div>

        <section id="update-progress-section" class="card pad" style="display: none;">
            <h2>Update läuft</h2>
            <p class="sub">Lass diese Seite offen, bis das Update fertig ist.</p>
            <div class="meter"><i id="progress-bar-fill" style="width: 0%;"></i></div>
            <p id="progress-text" role="status">Vorbereitung</p>
        </section>

        <section id="update-complete-section" class="card pad stack" style="display: none;">
            <h2>Update abgeschlossen</h2>
            <div id="update-results" class="prose"></div>
            <div class="actions">
                <button type="button" id="reload-page-btn" class="btn btn-primary">Seite neu laden</button>
            </div>
        </section>

        <section class="card pad">
            <div class="prose">
                <h2>Gut zu wissen</h2>
                <ul>
                    <li>Vor jedem Update legt die App ein Backup an.</li>
                    <li>Konfiguration, hochgeladene Dateien und Datenbank bleiben unverändert.</li>
                    <li>Schlägt das Update fehl, stellt die App den alten Stand wieder her.</li>
                    <li>Das Update kann einige Minuten dauern.</li>
                </ul>
            </div>
        </section>
    </main>

    <?php include $baseDir . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'layouts' . DIRECTORY_SEPARATOR . 'footer.php'; ?>

    <script>
        // Make config available to JavaScript
        window.updaterConfig = {
            currentVersion: <?php echo json_encode($currentVersion); ?>,
            updateInfo: <?php echo json_encode($updateInfo); ?>,
            csrfToken: <?php echo json_encode(getCSRFToken()); ?>,
            basePath: <?php echo json_encode($basePath); ?>
        };
    </script>
    <script src="updater.js?v=<?php echo urlencode(APP_VERSION); ?>"></script>
</body>
</html>
