<?php
/**
 * Read-only page view
 */
require_once dirname(__DIR__, 2) . '/bootstrap.php';

use App\Models\Einsatz;
use App\Services\AuthService;
use App\Services\ReadTokenService;

$config = include dirname(__DIR__, 2) . '/config/config.php';

$einsatz_id = (int)($_GET['einsatz_id'] ?? 0);
$token = $_GET['token'] ?? null;
$einsatz = false;

if (!isset($_GET['einsatz_id'])) {
    http_response_code(400);
    $problem = 'In diesem Link fehlt der Einsatz. Bitte scanne den QR-Code noch einmal oder lass dir den Link neu schicken.';
} elseif (!ReadTokenService::isValid($einsatz_id, $token)) {
    http_response_code(403);
    $problem = 'Dieser Link ist ungültig oder abgelaufen. Bitte lass dir den aktuellen QR-Code zeigen.';
} else {
    $einsatz = (new Einsatz())->getWithPersonal($einsatz_id);
    if (!$einsatz) {
        http_response_code(404);
        $problem = 'Diesen Einsatz gibt es nicht mehr.';
    } elseif (!empty($einsatz['endzeit'])) {
        $einsatz = false;
        http_response_code(410);
        $problem = 'Dieser Einsatz ist abgeschlossen. Mitlesen geht nur während des Einsatzes.';
    }
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>Einsatz mitlesen - Einsatztagebuch</title>
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
    <?php if ($einsatz): ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('css/read_only.css') ?>">
    <script src="<?= getVersionedAsset('js/read_only.js') ?>" defer></script>
    <?php endif; ?>
</head>
<body<?php if ($einsatz): ?> data-einsatz-id="<?= $einsatz_id ?>" data-read-token="<?= htmlspecialchars($token) ?>"<?php endif; ?>>
<?php include dirname(__DIR__) . '/layouts/header.php'; ?>
<main>
<?php if (!$einsatz): ?>
    <section class="card pad prose">
        <h1>Mitlesen nicht möglich</h1>
        <p role="alert"><?= htmlspecialchars($problem) ?></p>
    </section>
<?php else: ?>
    <div class="page-title">
        <div>
            <h1><?= htmlspecialchars(ucfirst($einsatz['einsatzart'] ?: 'Einsatz')) ?></h1>
            <p class="sub">Einsatz <?= htmlspecialchars($einsatz['einsatznummer']) ?>, nur Lesen</p>
        </div>
        <div class="operation-state">
            <span class="state state-air" id="operation-state">Einsatz läuft</span>
            <span class="clock" id="operation-clock" role="timer" aria-label="Einsatzdauer" data-since="<?= strtotime($einsatz['startzeit']) * 1000 ?>"></span>
        </div>
    </div>

    <p class="note note-stop" id="connection-error" role="alert" hidden></p>

    <div class="toolbar log-toolbar">
        <p class="sub" id="last-update">Lade Protokoll…</p>
        <div class="seg" id="log-order" role="group" aria-label="Reihenfolge">
            <button type="button" data-order="desc" aria-pressed="true">Neueste zuerst</button>
            <button type="button" data-order="asc" aria-pressed="false">Älteste zuerst</button>
        </div>
    </div>

    <div class="card">
        <table id="eintraegeTabelle" hidden>
            <thead class="visually-hidden"><tr><th>Uhrzeit</th><th>Eintrag</th></tr></thead>
            <tbody></tbody>
        </table>
        <p class="empty" id="log-empty">Lade Protokoll…</p>
    </div>
<?php endif; ?>
<?php if (AuthService::isAuthenticated()): ?>
    <div class="actions"><a href="/public/index.php?page=index" class="btn">Zurück zur Übersicht</a></div>
<?php endif; ?>
</main>
<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
</body>
</html>
