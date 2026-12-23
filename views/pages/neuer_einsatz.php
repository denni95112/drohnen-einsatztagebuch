<?php
/**
 * Neuer Einsatz page view
 */
require_once dirname(__DIR__, 2) . '/bootstrap.php';

use App\Controllers\UavBosController;
use App\Services\AuthService;
use App\Services\DashboardApiService;
use App\Services\UavBosApiService;
use App\Models\Personal;
use App\Utils\Validator;

AuthService::requireAuth();
requireCSRFToken();

$config = include dirname(__DIR__, 2) . '/config/config.php';
$dashboardApiManaged = DashboardApiService::isApiEnabled();
$uavBosEnabled = UavBosApiService::isEnabled();

if (isset($_POST['einsatz_starten'])) {
    if ($dashboardApiManaged) {
        DashboardApiService::syncPilotsToLocalPersonal(new Personal());
    }
    $einsatznummer = !empty($_POST['einsatznummer']) ? trim($_POST['einsatznummer']) : date('Ymd');
    $adresse = trim($_POST['adresse'] ?? '');
    $gps_lat = str_replace(',', '.', trim($_POST['gps_lat'] ?? ''));
    $gps_lng = str_replace(',', '.', trim($_POST['gps_lng'] ?? ''));
    $einsatzart = trim($_POST['einsatzart'] ?? '');
    $gruppenfuehrer_id = (int)($_POST['gruppenfuehrer_id'] ?? 0);
    $dokumentierende_id = (int)($_POST['dokumentierende_id'] ?? 0);

    if (empty($adresse)) {
        die("Fehler: Adresse ist erforderlich.");
    }
    if (empty($einsatzart)) {
        die("Fehler: Einsatzart ist erforderlich.");
    }
    if ($gruppenfuehrer_id <= 0 || $dokumentierende_id <= 0) {
        die("Fehler: Gruppenführer und dokumentierende Person müssen ausgewählt werden.");
    }
    
    if (!empty($gps_lat) && !Validator::gpsLatitude($gps_lat)) {
        die("Fehler: Ungültige GPS-Breitengrad.");
    }
    if (!empty($gps_lng) && !Validator::gpsLongitude($gps_lng)) {
        die("Fehler: Ungültige GPS-Längengrad.");
    }

    $createFlugstandort = $dashboardApiManaged && !empty($_POST['create_flugstandort']);
    if ($createFlugstandort) {
        if ($gps_lat === '' || $gps_lng === '' || !Validator::gpsLatitude($gps_lat) || !Validator::gpsLongitude($gps_lng)) {
            die("Fehler: Für „Als Flugstandort anlegen“ sind gültige Koordinaten erforderlich (GPS oder Karte).");
        }
    }

    $einsatzModel = new \App\Models\Einsatz();
    
    $einsatzData = [
        'einsatznummer' => $einsatznummer,
        'adresse' => Validator::sanitizeString($adresse),
        'gps_lat' => $gps_lat,
        'gps_lng' => $gps_lng,
        'einsatzart' => Validator::sanitizeString($einsatzart),
        'gruppenfuehrer_id' => $gruppenfuehrer_id,
        'dokumentierende_id' => $dokumentierende_id,
        'startzeit' => date('Y-m-d H:i:s')
    ];
    // Not checked against UAV-BOS: the start must not wait for an external service
    $missionId = $_POST['uavbos_mission_id'] ?? '';
    if ($uavBosEnabled && is_string($missionId) && UavBosController::isUuid($missionId)) {
        $running = $einsatzModel->getRunningByMission($missionId);
        if ($running) {
            die('Zu dieser Mission läuft schon ein Einsatz, es wurde kein zweiter gestartet. <a href="/public/index.php?page=dokumentation&amp;einsatz_id=' . (int)$running . '">Einsatz öffnen</a>');
        }
        $einsatzData['uavbos_mission_id'] = $missionId;
    }
    
    $einsatz_id = $einsatzModel->create($einsatzData);

    if (!empty($_POST['personal']) && is_array($_POST['personal'])) {
        $einsatzModel->addPersonnel($einsatz_id, $_POST['personal']);
    }

    $standortApi = '';
    if ($createFlugstandort) {
        $lat = (float) $gps_lat;
        $lng = (float) $gps_lng;
        $desc = 'Einsatz ' . $einsatznummer . ' (Einsatzdoku #' . $einsatz_id . ')';
        $apiResult = DashboardApiService::createLocation(
            $adresse,
            $lat,
            $lng,
            $desc,
            false
        );
        $standortApi = $apiResult['success'] ? '1' : '0';
    }

    $redir = '/public/index.php?page=dokumentation&einsatz_id=' . $einsatz_id;
    if ($standortApi !== '') {
        $redir .= '&standort_api=' . $standortApi;
    }
    header('Location: ' . $redir);
    exit;
}

$personalModel = new Personal();
$personal = DashboardApiService::getSelectablePersonal($personalModel);
usort($personal, function ($a, $b) {
    return strcmp((string)$a['vorname'], (string)$b['vorname']) ?: strcmp((string)$a['nachname'], (string)$b['nachname']);
});
$einsatzarten = \App\Models\Einsatz::ARTEN;
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Neuer Einsatz - Einsatztagebuch</title>
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('vendor/leaflet/leaflet.css') ?>">
    <link rel="stylesheet" href="<?= getVersionedAsset('css/neuer_einsatz.css') ?>">
    <script src="<?= getVersionedAsset('vendor/leaflet/leaflet.js') ?>"></script>
    <script>
        window.neuerEinsatzConfig = {
            dashboardApi: <?= $dashboardApiManaged ? 'true' : 'false' ?>,
            uavBos: <?= $uavBosEnabled ? 'true' : 'false' ?>
        };
    </script>
    <script src="<?= getVersionedAsset('js/address.js') ?>" defer></script>
    <script src="<?= getVersionedAsset('js/neuer_einsatz.js') ?>" defer></script>
</head>
<body>
<?php include dirname(__DIR__) . '/layouts/header.php'; ?>
<main>
    <div class="page-title"><h1>Neuer Einsatz</h1></div>

    <?php if (!$personal): ?>
        <p class="note note-air">
            <?php if ($dashboardApiManaged): ?>
                Aus dem Flug- und Dienstbuch kamen keine Piloten. Lege sie dort an oder prüfe die Verbindung in der Verwaltung.
            <?php elseif (AuthService::isAdminAuthenticated()): ?>
                Es ist noch niemand angelegt. Ein Einsatz braucht Gruppenführung und Dokumentation. <a href="/public/index.php?page=personal">Personal anlegen</a>
            <?php else: ?>
                Es ist noch niemand angelegt. Ein Einsatz braucht Gruppenführung und Dokumentation. Bitte einen Admin, das Personal anzulegen.
            <?php endif; ?>
        </p>
    <?php endif; ?>

    <?php if ($uavBosEnabled): ?>
        <section class="card pad mission-card" aria-labelledby="mission-title">
            <div class="page-title">
                <h2 id="mission-title">Mission aus UAV-BOS</h2>
                <button type="button" class="btn btn-small" id="mission-reload" hidden>Neu laden</button>
            </div>
            <div class="mission-list" id="mission-list" role="group" aria-labelledby="mission-title" hidden></div>
            <p class="hint" id="mission-status" role="status">Laufende Missionen werden geladen…</p>
            <button type="button" class="btn btn-small mission-clear" id="mission-clear" hidden>Auswahl aufheben</button>
        </section>
    <?php endif; ?>

    <form method="post" action="/public/index.php?page=neuer_einsatz" class="card pad" id="new-operation-form">
        <?= csrfField() ?>
        <input type="hidden" id="gps_lat" name="gps_lat">
        <input type="hidden" id="gps_lng" name="gps_lng">
        <?php if ($uavBosEnabled): ?>
        <input type="hidden" id="uavbos_mission_id" name="uavbos_mission_id" autocomplete="off">
        <?php endif; ?>
        <div class="form">
            <div class="field" role="radiogroup" aria-labelledby="art-label">
                <span class="label" id="art-label">Art des Einsatzes</span>
                <div class="chips">
                    <?php foreach ($einsatzarten as $art): ?>
                        <label class="chip"><input type="radio" name="einsatzart" value="<?= htmlspecialchars($art) ?>" required><span><?= htmlspecialchars(ucfirst($art)) ?></span></label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="field">
                <label for="adresse">Einsatzort</label>
                <input type="text" name="adresse" id="adresse" placeholder="Straße und Ort" pattern=".*\S.*" title="Adresse oder Beschreibung des Ortes" autocomplete="off" required>
                <div class="actions">
                    <button type="button" class="btn" id="gps-btn"><?= icon('pin') ?><span id="gps-btn-text">Mein Standort</span></button>
                    <button type="button" class="btn" id="map-picker-open"><?= icon('map') ?>Auf Karte wählen</button>
                </div>
                <p class="hint" id="position-status" role="status">Noch keine Koordinaten (optional).</p>
                <?php if ($dashboardApiManaged): ?>
                <label class="check">
                    <input type="checkbox" name="create_flugstandort" id="create_flugstandort" value="1">
                    Auch als Standort im Flug- und Dienstbuch anlegen
                </label>
                <p class="error-message" id="flugstandort-error" role="alert" hidden></p>
                <?php endif; ?>
            </div>

            <div class="cols">
                <div class="field">
                    <label for="gruppenfuehrer_id">Gruppenführung</label>
                    <select name="gruppenfuehrer_id" id="gruppenfuehrer_id" required>
                        <option value="">Bitte wählen</option>
                        <?php foreach ($personal as $p): ?>
                            <option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['vorname'] . ' ' . $p['nachname']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="dokumentierende_id">Dokumentation</label>
                    <select name="dokumentierende_id" id="dokumentierende_id" required>
                        <option value="">Bitte wählen</option>
                        <?php foreach ($personal as $p): ?>
                            <option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['vorname'] . ' ' . $p['nachname']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <?php if ($personal): ?>
            <div class="field" role="group" aria-labelledby="anwesend-label">
                <span class="label" id="anwesend-label">Anwesend</span>
                <div class="chips">
                    <?php foreach ($personal as $p): ?>
                        <label class="chip"><input type="checkbox" name="personal[]" value="<?= (int)$p['id'] ?>"><span><?= htmlspecialchars($p['vorname'] . ' ' . $p['nachname']) ?></span></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="field">
                <label for="einsatznummer">Einsatznummer (optional)</label>
                <input type="text" name="einsatznummer" id="einsatznummer" placeholder="<?= date('Ymd') ?>" autocomplete="off" aria-describedby="einsatznummer-hint">
                <p class="hint" id="einsatznummer-hint">Bleibt das Feld leer, wird die Nummer aus dem Datum gebildet. Du kannst sie später ändern.</p>
            </div>

            <button type="submit" name="einsatz_starten" class="btn btn-primary btn-big">Einsatz starten</button>
        </div>
    </form>
</main>

<div id="map-picker-modal" class="modal" role="dialog" aria-modal="true" aria-labelledby="map-modal-title">
    <div class="modal-content map-dialog" tabindex="-1">
        <button type="button" class="modal-close" id="map-modal-close" aria-label="Schließen">&times;</button>
        <div>
            <h2 id="map-modal-title">Einsatzort auf der Karte</h2>
            <p class="sub">Suche einen Ort oder tippe auf die Karte. Den Marker kannst du ziehen.</p>
        </div>
        <div class="map-search">
            <input type="search" id="map-search-q" placeholder="Stadt, PLZ oder Adresse" aria-label="Ort suchen" autocomplete="off" maxlength="200">
            <button type="button" class="btn" id="map-search-btn">Suchen</button>
        </div>
        <p id="map-search-msg" class="hint" role="status" hidden></p>
        <ul id="map-search-results" class="card list map-results" aria-label="Suchergebnisse" hidden></ul>
        <div id="map-picker-container" class="map"></div>
        <div class="actions">
            <button type="button" class="btn btn-primary" id="map-modal-apply" disabled>Übernehmen</button>
            <button type="button" class="btn" id="map-modal-cancel">Abbrechen</button>
        </div>
    </div>
</div>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
</body>
</html>
