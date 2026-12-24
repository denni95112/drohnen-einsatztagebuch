<?php
/**
 * Situation monitor: map, drones, weather and latest log entries on one screen.
 * With login it follows the running operation, with a token it shows exactly one operation.
 */
require_once dirname(__DIR__, 2) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/icons.php';

use App\Models\Einsatz;
use App\Services\AuthService;
use App\Services\ReadTokenService;

// Map tiles need the origin as referrer, but no other server may see the token
header('Referrer-Policy: strict-origin');
header(contentSecurityPolicy('https:'));

$einsatz_id = (int)($_GET['einsatz_id'] ?? 0);
$token = $_GET['token'] ?? null;
$hasToken = $einsatz_id > 0 && ReadTokenService::isValid($einsatz_id, $token, ReadTokenService::MONITOR);
$loggedIn = AuthService::isAuthenticated();

$problem = '';
if (!$hasToken && !$loggedIn) {
    http_response_code(403);
    if ($token === null) {
        $problem = 'Melde dich an, um den Lagemonitor zu sehen. Ohne Anmeldung brauchst du den QR-Code oder Link von der Startseite des Einsatztagebuchs.';
    } elseif ($einsatz_id <= 0) {
        $problem = 'In diesem Link fehlt der Einsatz. Bitte scanne den QR-Code noch einmal oder lass dir den Link neu schicken.';
    } else {
        $problem = 'Dieser Link ist ungültig oder abgelaufen. Bitte lass dir den aktuellen QR-Code zeigen.';
    }
} elseif ($einsatz_id > 0) {
    $einsatz = (new Einsatz())->find($einsatz_id);
    if (!$einsatz || !empty($einsatz['endzeit'])) {
        http_response_code(410);
        $problem = $einsatz ? 'Dieser Einsatz ist abgeschlossen. Den Lagemonitor gibt es nur während des Einsatzes.' : 'Diesen Einsatz gibt es nicht mehr.';
    }
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="strict-origin">
    <title>Lagemonitor - Einsatztagebuch</title>
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
    <?php if ($problem === ''): ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('vendor/leaflet/leaflet.css') ?>">
    <link rel="stylesheet" href="<?= getVersionedAsset('css/live_map.css') ?>">
    <link rel="stylesheet" href="<?= getVersionedAsset('css/streams.css') ?>">
    <link rel="stylesheet" href="<?= getVersionedAsset('css/lagemonitor.css') ?>">
    <link rel="stylesheet" href="<?= getVersionedAsset('css/flugzeit.css') ?>">
    <script src="<?= getVersionedAsset('vendor/leaflet/leaflet.js') ?>" defer></script>
    <script src="<?= getVersionedAsset('js/live_map.js') ?>" defer></script>
    <script src="<?= getVersionedAsset('js/streams.js') ?>" defer></script>
    <script src="<?= getVersionedAsset('js/flugzeit.js') ?>" defer></script>
    <script src="<?= getVersionedAsset('js/lagemonitor.js') ?>" defer></script>
    <?php endif; ?>
</head>
<?php if ($problem !== ''): ?>
<body>
<?php include dirname(__DIR__) . '/layouts/header.php'; ?>
<main>
    <section class="card pad prose">
        <h1>Lagemonitor nicht möglich</h1>
        <p role="alert"><?= htmlspecialchars($problem) ?></p>
        <?php if (!$loggedIn && $token === null): ?><div class="actions"><a href="/public/index.php?page=login" class="btn btn-primary">Anmelden</a></div><?php endif; ?>
    </section>
</main>
<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
</body>
<?php else: ?>
<body class="monitor" data-einsatz-id="<?= $einsatz_id > 0 ? $einsatz_id : '' ?>" data-token="<?= $hasToken ? htmlspecialchars($token) : '' ?>" data-version="<?= htmlspecialchars(APP_VERSION) ?>" data-timezone="<?= htmlspecialchars(date_default_timezone_get()) ?>">
<?= iconSprite() ?>
<header class="monitor-head">
    <div class="monitor-title">
        <h1 id="monitor-title">Lagemonitor</h1>
        <p id="monitor-subtitle"><?= htmlspecialchars($config['navigation_title'] ?? 'Einsatztagebuch') ?></p>
    </div>
    <span class="state" id="monitor-state" hidden></span>
    <dl class="monitor-times" id="monitor-times" hidden>
        <div><dt>Einsatzdauer</dt><dd class="clock" id="monitor-duration" role="timer"></dd></div>
        <div><dt>Uhrzeit</dt><dd class="num" data-clock></dd></div>
    </dl>
    <div class="actions">
        <button type="button" class="btn btn-small" id="monitor-fullscreen" hidden><?= icon('screen') ?><span>Vollbild</span></button>
        <button type="button" class="btn btn-small" data-theme-toggle title="Helle oder dunkle Ansicht"><?= icon('theme') ?><span class="visually-hidden">Dunkle Ansicht</span></button>
        <?php if ($loggedIn): ?><a class="btn btn-small" href="/public/index.php?page=index" title="Zur Startseite"><?= icon('home') ?><span class="visually-hidden">Zur Startseite</span></a><?php endif; ?>
    </div>
</header>
<p class="note note-stop" id="monitor-alert" role="alert" hidden></p>
<div class="turn-hints" id="monitor-hints" role="alert" hidden></div>

<main class="monitor-idle" id="monitor-idle">
    <p class="num monitor-clock" data-clock hidden></p>
    <h2 id="idle-title">Lage wird geladen…</h2>
    <p id="idle-text"></p>
    <a class="btn btn-primary" id="idle-login" href="/public/index.php?page=login" hidden>Anmelden</a>
</main>

<main class="monitor-live" id="monitor-live" hidden>
    <div class="monitor-main">
    <section class="card monitor-map" id="monitor-map-card" aria-label="Karte">
        <div id="monitor-map"></div>
        <p class="note" id="map-hint" hidden>Für diesen Einsatz ist kein Ort auf der Karte gespeichert.</p>
    </section>
    <section class="monitor-streams" id="monitor-streams" aria-label="Livestreams" hidden></section>
    </div>
    <p class="monitor-nothing" id="monitor-nothing" hidden>Für den Lagemonitor ist nichts ausgewählt. Das geht im Einsatz unter „Lagemonitor“.</p>
    <div class="monitor-side">
        <section class="monitor-drones" id="monitor-drones" aria-labelledby="drones-title">
            <h2 id="drones-title">Drohnen</h2>
            <div class="live-cards" id="monitor-cards"></div>
            <p class="sub" id="drones-more" hidden></p>
            <p class="sub" id="drones-hint" hidden></p>
        </section>
        <section class="monitor-weather" id="monitor-weather" aria-labelledby="weather-title" hidden>
            <h2 id="weather-title">Wetter</h2>
            <p id="weather-text"></p>
        </section>
        <section class="monitor-log" id="monitor-log" aria-labelledby="log-title">
            <h2 id="log-title">Letzte Einträge</h2>
            <ol id="monitor-entries"></ol>
            <p class="sub" id="log-empty" hidden>Noch keine Einträge.</p>
        </section>
        <p class="sub" id="monitor-updated"></p>
    </div>
</main>
</body>
<?php endif; ?>
</html>
