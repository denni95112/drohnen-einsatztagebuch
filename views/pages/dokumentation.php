<?php
/**
 * Dokumentation page view
 */
require_once dirname(__DIR__, 2) . '/bootstrap.php';

use App\Services\AuthService;
use App\Services\DashboardApiService;
use App\Services\FlightTimeService;
use App\Services\MonitorService;
use App\Services\UavBosApiService;
use App\Models\Einsatz;
use App\Models\Dokumentation;
use App\Models\Personal;
use App\Models\Drohne;
use App\Models\Stream;
use App\Utils\Validator;

AuthService::requireAuth();
requireCSRFToken();

header(contentSecurityPolicy('https:'));

$config = include dirname(__DIR__, 2) . '/config/config.php';
$dashboardApiManaged = DashboardApiService::isApiEnabled();
$uavBosEnabled = UavBosApiService::isEnabled();
$dashboardEnabled = $dashboardApiManaged || !empty($config['path_to_dashboard_db']);

if (!isset($_GET['einsatz_id'])) {
    die("Keine Einsatz-ID angegeben.");
}
$einsatz_id = (int)$_GET['einsatz_id'];

// A completed operation can no longer be changed, except for its number
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['einsatznummer_aktualisieren'])) {
    $aktuellerEinsatz = (new Einsatz())->find($einsatz_id);
    if (!$aktuellerEinsatz || !empty($aktuellerEinsatz['endzeit'])) {
        http_response_code(409);
        die("Einsatz nicht gefunden oder bereits abgeschlossen. Es wurde nichts geändert.");
    }
}

// Handle form submissions via API
if (isset($_POST['einsatznummer_aktualisieren'])) {
    $einsatznummer = trim($_POST['einsatznummer'] ?? '');
    $einsatzModel = new Einsatz();
    $einsatzModel->update($einsatz_id, ['einsatznummer' => $einsatznummer]);
    header("Location: /public/index.php?page=dokumentation&einsatz_id=" . $einsatz_id);
    exit;
}

if (isset($_POST['einsatzdaten_aktualisieren'])) {
    $einsatzart = trim((string)($_POST['einsatzart'] ?? ''));
    $adresse = trim(preg_replace('/\s+/u', ' ', (string)($_POST['adresse'] ?? '')) ?? '');
    $lat = trim((string)($_POST['gps_lat'] ?? ''));
    $lng = trim((string)($_POST['gps_lng'] ?? ''));
    $hasPosition = is_numeric($lat) && is_numeric($lng);
    if ($einsatzart === '' || $adresse === '' || ($hasPosition && (!Validator::gpsLatitude($lat) || !Validator::gpsLongitude($lng)))) {
        http_response_code(422);
        die("Art und Einsatzort dürfen nicht leer sein, Koordinaten müssen gültig sein. Es wurde nichts geändert.");
    }
    (new Einsatz())->correct($einsatz_id, $einsatzart, $adresse, $hasPosition ? [$lat, $lng] : null);
    header("Location: /public/index.php?page=dokumentation&einsatz_id=" . $einsatz_id);
    exit;
}

if (isset($_POST['eintrag_speichern']) && !empty($_POST['text'])) {
    $dokumentationModel = new Dokumentation();
    $dokumentationModel->addEntry($einsatz_id, trim($_POST['text']));
    header("Location: /public/index.php?page=dokumentation&einsatz_id=" . $einsatz_id);
    exit;
}

$einsatzModel = new Einsatz();
$einsatz = $einsatzModel->getWithPersonal($einsatz_id);
if (!$einsatz) {
    die("Einsatz nicht gefunden.");
}
$einsatz_abgeschlossen = !empty($einsatz['endzeit']);
$uavBosActive = $uavBosEnabled && !$einsatz_abgeschlossen;
$missionLinked = $uavBosActive && !empty($einsatz['uavbos_mission_id']);
$weatherStation = $uavBosActive ? (string)($einsatz['weather_station_id'] ?? '') : '';

$personal = $einsatzModel->getPersonnel($einsatz_id);

$drohnenModel = new Drohne();
$drohnen = $dashboardApiManaged ? DashboardApiService::getDrones() : $drohnenModel->getAllOrdered();

$dokumentationModel = new Dokumentation();
$eintraege = $dokumentationModel->getByEinsatzId($einsatz_id, 'DESC');

// Selectable: active persons, plus those already assigned (they may have been deactivated since)
$personalModel = new Personal();
$personal_gesamt = $einsatz_abgeschlossen ? [] : array_values(
    array_column($personal, null, 'id') + array_column(DashboardApiService::getSelectablePersonal($personalModel), null, 'id')
);
usort($personal_gesamt, function ($a, $b) {
    return strcmp((string)$a['vorname'], (string)$b['vorname']) ?: strcmp((string)$a['nachname'], (string)$b['nachname']);
});

if (isset($_POST['personal_aktualisieren'])) {
    $personalIds = array_values(array_intersect(
        array_map('intval', (array)($_POST['personal'] ?? [])),
        array_map('intval', array_column($personal_gesamt, 'id'))
    ));
    $einsatzModel->updatePersonnel($einsatz_id, $personalIds);
    header("Location: /public/index.php?page=dokumentation&einsatz_id=" . $einsatz_id);
    exit;
}

$locations = $dashboardApiManaged ? DashboardApiService::getLocations() : [];

$personal_anwesend_ids = array_column($personal, 'id');
$anwesendMap = array_flip($personal_anwesend_ids);

// Durations are calculated here, the clock and time zone of the device may be wrong
$startTimestamp = strtotime((string)$einsatz['startzeit']) ?: time();
$endTimestamp = $einsatz_abgeschlossen ? strtotime($einsatz['endzeit']) : time();
$elapsedSeconds = max(0, $endTimestamp - $startTimestamp);
$elapsedMinutes = intdiv($elapsedSeconds, 60);
$startDay = date('Y-m-d', $startTimestamp);

$personName = function (array $p): string {
    return trim(($p['vorname'] ?? '') . ' ' . ($p['nachname'] ?? '')) ?: (string)($p['name'] ?? '');
};
$e = function ($text): string {
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
};
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $e(ucfirst($einsatz['einsatzart'])) ?>, Einsatz <?= $e($einsatz['einsatznummer']) ?> - Einsatztagebuch</title>
    <meta name="csrf-token" content="<?= $e(getCSRFToken()) ?>">
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
    <?php if ($uavBosActive): ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('vendor/leaflet/leaflet.css') ?>">
    <link rel="stylesheet" href="<?= getVersionedAsset('css/live_map.css') ?>">
    <?php endif; ?>
    <?php if (!$einsatz_abgeschlossen): ?><link rel="stylesheet" href="<?= getVersionedAsset('css/streams.css') ?>"><?php endif; ?>
    <?php if (!$einsatz_abgeschlossen && FlightTimeService::isEnabled()): ?><link rel="stylesheet" href="<?= getVersionedAsset('css/flugzeit.css') ?>"><?php endif; ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('css/dokumentation.css') ?>">
</head>
<body<?= $einsatz_abgeschlossen ? '' : ' class="has-side"' ?> data-einsatz-id="<?= $einsatz_id ?>" data-dashboard-enabled="<?= $dashboardEnabled ? '1' : '0' ?>" data-start-day="<?= $startDay ?>" data-uavbos-mission="<?= $missionLinked ? $e($einsatz['uavbos_mission_id']) : '' ?>">
<?php include dirname(__DIR__) . '/layouts/header.php'; ?>
<div class="columns">
<main>
    <?php $missionResult = $einsatz_abgeschlossen && !empty($einsatz['uavbos_mission_id']) ? ($_GET['mission'] ?? '') : ''; ?>
    <?php if ($missionResult === 'closed'): ?>
        <p class="note note-ok" role="status">Die Mission in UAV-BOS ist auch beendet.</p>
    <?php elseif ($missionResult === 'forbidden' || $missionResult === 'failed'): ?>
        <div class="note note-air stack" role="alert">
            <p>Der Einsatz ist abgeschlossen, die Mission in UAV-BOS läuft aber noch. <?= $missionResult === 'forbidden'
                ? 'Dem API-Key fehlt das Recht missions:write oder die Mission gehört einer anderen Einheit. Beende sie in UAV-BOS von Hand.'
                : 'UAV-BOS hat nicht wie erwartet geantwortet. Versuche es noch einmal oder beende sie dort von Hand.' ?></p>
            <button type="button" class="btn btn-small" id="mission-retry">Mission noch einmal beenden</button>
        </div>
    <?php endif; ?>
    <?php if (isset($_GET['standort_api'])): ?>
        <?php if ($_GET['standort_api'] === '1'): ?>
            <p class="note note-ok" role="status">Der Flugstandort wurde im Flug- und Dienstbuch angelegt.</p>
        <?php else: ?>
            <p class="note note-air" role="alert">Der Flugstandort konnte im Flug- und Dienstbuch nicht angelegt werden. Lege ihn dort von Hand an.</p>
        <?php endif; ?>
    <?php endif; ?>

    <header class="operation<?= $einsatz_abgeschlossen ? '' : ' running' ?>">
        <div>
            <?php if ($einsatz_abgeschlossen): ?><span class="state">Einsatz abgeschlossen</span><?php endif; ?>
            <h1><?= $e(implode(', ', array_filter([ucfirst($einsatz['einsatzart']), $einsatz['adresse']]))) ?></h1>
            <p>Einsatz <?= $e($einsatz['einsatznummer']) ?><?= $einsatz['gruppenfuehrer'] ? ', Gruppenführung ' . $e($einsatz['gruppenfuehrer']) : '' ?></p>
            <?php if ($uavBosActive): ?><p id="weather"<?= $weatherStation === '' ? ' hidden' : '' ?>>Wetter wird geladen…</p><?php endif; ?>
        </div>
        <?php if ($einsatz_abgeschlossen): ?>
            <dl class="times">
                <div><dt>Beginn</dt><dd class="num"><?= date('d.m.Y, H:i', $startTimestamp) ?></dd></div>
                <div><dt>Ende</dt><dd class="num"><?= date(date('Y-m-d', $endTimestamp) === $startDay ? 'H:i' : 'd.m.Y, H:i', $endTimestamp) ?></dd></div>
                <div><dt>Dauer</dt><dd class="num"><?= $formatDauer($einsatz['startzeit'], $einsatz['endzeit']) ?></dd></div>
            </dl>
        <?php else: ?>
            <div class="elapsed">
                <span class="clock" id="operation-clock" data-elapsed="<?= $elapsedSeconds ?>" role="timer" aria-label="Einsatzdauer"><?= sprintf('%d:%02d:%02d', intdiv($elapsedSeconds, 3600), $elapsedMinutes % 60, $elapsedSeconds % 60) ?></span>
                <span>seit <?= $startDay === date('Y-m-d') ? '' : date('d.m., ', $startTimestamp) ?><?= date('H:i', $startTimestamp) ?> Uhr</span>
            </div>
        <?php endif; ?>
    </header>

    <?php if (!$einsatz_abgeschlossen && FlightTimeService::isEnabled()): ?>
    <div class="turn-hints" id="turn-hints" role="alert" hidden></div>
    <?php endif; ?>

    <?php if (!$einsatz_abgeschlossen):
        $lockedPilots = [];
        foreach ($dashboardApiManaged ? DashboardApiService::getPilots() : [] as $apiPilot) {
            if (!empty($apiPilot['is_locked_license'])) {
                $lockedPilots[(int)$apiPilot['dashboard_id']] = true;
            }
        }
        $personalOptionsCopilot = '';
        $personalOptionsPilot = '';
        foreach ($personal as $p) {
            $name = $e($personName($p));
            $opt = "<option value=\"{$name}\">{$name}</option>";
            $personalOptionsCopilot .= $opt;
            // A co-pilot may fly along without a valid license
            if (!isset($lockedPilots[(int)($p['dashboard_id'] ?? 0)])) {
                $personalOptionsPilot .= $opt;
            }
        }
    ?>
    <?php if (!$drohnen): ?>
        <p class="note note-air"><?= $dashboardApiManaged
            ? 'Vom Flug- und Dienstbuch kamen keine Drohnen. Prüfe, ob es erreichbar ist und dort Drohnen angelegt sind, und lade die Seite neu. Einträge ins Protokoll sind trotzdem möglich.'
            : 'Es ist noch keine Drohne angelegt. Als Admin legst du sie im Menü unter „Drohnen“ an.' ?></p>
    <?php endif; ?>
    <div class="lanes">
        <?php foreach ($drohnen as $drohne): $key = 'd' . (int)$drohne['id']; ?>
        <section class="card pad quick-action" id="drohne-<?= (int)$drohne['id'] ?>" data-drohne-id="<?= (int)$drohne['id'] ?>" data-drohne-name="<?= $e($drohne['name']) ?>" data-uavbos-device="<?= $e($drohne['uavbos_device_id'] ?? '') ?>">
            <div class="lane-head">
                <h2><?= $e($drohne['name']) ?></h2>
                <span class="num height" title="Flughöhe aus UAV-BOS" hidden></span>
                <span class="state state-ok ground">Am Boden</span>
                <span class="clock flugdauer" role="timer" aria-label="Flugdauer" hidden>0:00</span>
            </div>
            <div class="crew">
                <div class="field">
                    <label for="pilot-<?= $key ?>">Pilot</label>
                    <select class="pilot" id="pilot-<?= $key ?>"><?= $personalOptionsPilot ?></select>
                </div>
                <div class="field">
                    <label for="copilot-<?= $key ?>">Co-Pilot</label>
                    <select class="copilot" id="copilot-<?= $key ?>"><?= $personalOptionsCopilot ?></select>
                </div>
                <div class="field">
                    <label for="akku-<?= $key ?>">Akku</label>
                    <input type="text" class="akku" id="akku-<?= $key ?>" placeholder="Nummer" autocomplete="off"<?= $dashboardEnabled ? ' inputmode="numeric" maxlength="3"' : '' ?>>
                </div>
                <?php if (!empty($locations)): ?>
                <div class="field location">
                    <label for="standort-<?= $key ?>">Flugstandort</label>
                    <select class="flugstandort" id="standort-<?= $key ?>">
                        <option value="">Bitte wählen</option>
                        <?php foreach ($locations as $loc): ?>
                        <option value="<?= (int)($loc['id'] ?? 0) ?>"><?= $e($loc['location_name'] ?? '') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
            </div>
            <button type="button" class="btn btn-big btn-primary flight" data-status="gelandet">Gestartet</button>
            <div class="reports">
                <button type="button" class="btn" data-report=" meldet Person gefunden.">Person gefunden</button>
                <button type="button" class="btn btn-danger" data-report=" meldet technische Störung.">Störung</button>
            </div>
            <p class="note note-stop message" role="alert" hidden></p>
        </section>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="log-area<?= $missionLinked ? ' with-live' : '' ?>" id="log-area">
    <?php if (!$einsatz_abgeschlossen): ?>
    <section class="card entry-card" aria-label="Neuer Eintrag">
        <form id="newEntryForm" class="entry" method="post" action="<?= $e($_SERVER['REQUEST_URI'] ?? '') ?>">
            <?= csrfField() ?>
            <input type="hidden" name="eintrag_speichern" value="1">
            <textarea name="text" id="textEntry" rows="1" required placeholder="Eintrag ins Protokoll" aria-label="Eintrag ins Protokoll" aria-keyshortcuts="Control+Enter"></textarea>
            <button type="submit" class="btn btn-primary" title="Strg+Enter">Eintragen</button>
            <p class="note note-stop message" id="entry-message" role="alert" hidden></p>
        </form>
    </section>
    <?php endif; ?>

    <?php if (!$einsatz_abgeschlossen): ?>
    <div class="side">
    <?php if ($uavBosActive): ?>
    <details class="card change live" id="live" open data-leaflet="<?= $e(getVersionedAsset('vendor/leaflet/leaflet.js')) ?>"<?= $missionLinked ? '' : ' hidden' ?>>
        <summary>Live-Lage</summary>
        <p class="note note-stop message" id="live-message" role="alert" hidden></p>
        <div class="live-body" id="live-body">
            <p class="note note-air" id="live-note" hidden></p>
            <div id="live-map" role="region" aria-label="Karte mit Einsatzort und Drohnen"></div>
            <div class="live-cards" id="live-drones"></div>
            <div class="live-foot">
                <span class="hint" id="live-time">Wird geladen…</span>
            </div>
        </div>
    </details>
    <?php endif; ?>

    <details class="card change" id="streams" data-state="<?= $e(json_encode(['streams' => (new Stream())->getForEinsatz($einsatz_id), 'shared' => !empty($einsatz['streams_shared'])])) ?>">
        <summary>Livestreams <span class="sub" id="streams-count"></span></summary>
        <div class="pad stack">
            <ul class="streams-list" id="streams-list"></ul>
            <p class="note note-stop message" id="streams-message" role="alert" hidden></p>
            <div class="stack" id="streams-frames"></div>
            <form class="stack" id="stream-form">
                <div class="field">
                    <label for="stream-url">Weiteren Stream hinzufügen</label>
                    <input type="text" id="stream-url" placeholder="Freigabe-Link oder iframe-Code" autocomplete="off" required>
                </div>
                <div class="field">
                    <label for="stream-name">Name (optional)</label>
                    <input type="text" id="stream-name" maxlength="60" placeholder="z. B. Wärmebild" autocomplete="off">
                </div>
                <div><button type="submit" class="btn">Hinzufügen</button></div>
            </form>
            <p class="hint">Gilt nur für diesen Einsatz. Feste Links trägt ein Admin in der Verwaltung ein.</p>
        </div>
    </details>
    <?php $monitorUrl = MonitorService::getUrl($einsatz_id); ?>
    <details class="card change" id="monitor" data-state="<?= $e(json_encode(['items' => MonitorService::getItems($einsatz), 'shared' => !empty($einsatz['streams_shared'])])) ?>">
        <summary>Lagemonitor</summary>
        <div class="pad stack">
            <div class="field" role="group" aria-labelledby="monitor-items-label">
                <span class="label" id="monitor-items-label">Das zeigt der Lagemonitor</span>
                <div id="monitor-items"></div>
                <p class="hint">Gilt für alle Bildschirme, auf denen dieser Einsatz läuft. Änderungen erscheinen dort nach wenigen Sekunden.</p>
            </div>
            <p class="note note-stop message" id="monitor-message" role="alert" hidden></p>
            <div><a class="btn" href="/public/index.php?page=lagemonitor&amp;einsatz_id=<?= $einsatz_id ?>" target="_blank" rel="noopener">Lagemonitor öffnen</a></div>
            <?php if ($monitorUrl !== ''): ?>
            <div class="monitor-share stack">
                <div>
                    <h3>Teilen ohne Anmeldung</h3>
                    <p class="hint">Der Link gilt nur für diesen Einsatz und nur, bis du ihn abschließt.</p>
                </div>
                <img class="qr" id="monitor-qr" data-src="/api/v1/qr?data=<?= urlencode($monitorUrl) ?>" width="200" height="200" alt="QR-Code für den Lagemonitor">
                <input type="text" id="monitor-link" value="<?= $e($monitorUrl) ?>" readonly aria-label="Link zum Lagemonitor">
                <div><button type="button" class="btn" id="copy-monitor-link">Link kopieren</button></div>
                <p class="hint" id="copy-monitor-status" role="status" hidden></p>
                <label class="check" id="streams-share"><input type="checkbox" id="streams-shared" autocomplete="off"> Streams auch über diesen Link zeigen</label>
            </div>
            <?php endif; ?>
        </div>
    </details>
    </div>
    <?php endif; ?>

    <section class="card log-card" aria-labelledby="log-title">
        <div class="list-head log-head">
            <h2 id="log-title">Protokoll</h2>
            <button type="button" class="btn btn-small" id="log-order">Älteste zuerst</button>
        </div>
        <table id="eintraegeTabelle" class="log">
            <thead class="visually-hidden">
                <tr><th>Nr.</th><th>Zeitpunkt</th><th>Text</th></tr>
            </thead>
            <tbody>
                <?php foreach ($eintraege as $eintrag): $time = strtotime($eintrag['zeitpunkt']); ?>
                <tr>
                    <td class="num"><?= (int)$eintrag['zeilennummer'] ?></td>
                    <td class="num"><time datetime="<?= date('Y-m-d\TH:i:s', $time) ?>" title="<?= date('d.m.Y, H:i:s', $time) ?>"><?= date(date('Y-m-d', $time) === $startDay ? 'H:i' : 'd.m. H:i', $time) ?></time></td>
                    <td><?= $e($eintrag['text']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="empty" id="log-empty"<?= $eintraege ? ' hidden' : '' ?>><?= $einsatz_abgeschlossen ? 'Keine Einträge.' : 'Noch keine Einträge.' ?></p>
    </section>
    </div>

    <?php if ($uavBosActive): ?>
    <details class="card change" id="uavbos">
        <summary>UAV-BOS: Mission und Wetter <span class="sub" id="uavbos-state"><?= $missionLinked ? 'Mission ausgewählt' : 'keine Mission' ?></span></summary>
        <div class="pad stack">
            <div class="number-form">
                <div class="field">
                    <label for="uavbos-mission">Mission</label>
                    <select id="uavbos-mission" disabled><option value="">Missionen werden geladen…</option></select>
                </div>
                <button type="button" class="btn" id="uavbos-save" disabled>Mission speichern</button>
            </div>
            <p class="hint">Solange diese Seite offen ist, werden die Flughöhen der Mission jede Minute abgefragt und Änderungen ab 1 m ins Protokoll eingetragen. Das PDF enthält zusätzlich Drohnen, Flugbücher und Flugroute der Mission.</p>
            <p class="note note-stop message" id="uavbos-message" role="alert" hidden></p>
            <div class="stack weather-form">
                <label class="check"><input type="checkbox" id="weather-on" autocomplete="off" data-station="<?= $e($weatherStation) ?>" aria-describedby="weather-hint"<?= $weatherStation !== '' ? ' checked' : '' ?>> Wetterstation einbeziehen</label>
                <div class="field" id="weather-choice" hidden>
                    <label for="weather-station">Station</label>
                    <select id="weather-station" autocomplete="off"></select>
                </div>
                <p class="hint" id="weather-hint">Das aktuelle Wetter steht dann oben auf der Seite. Es wird beim Einschalten und bei jedem Drohnenstart ins Protokoll eingetragen.</p>
                <p class="hint" id="weather-progress" role="status" hidden></p>
                <p class="note note-stop message" id="weather-message" role="alert" hidden></p>
            </div>
        </div>
    </details>
    <?php endif; ?>

    <details class="card change" id="edit-operation">
        <summary><?= $einsatz_abgeschlossen ? 'Einsatznummer ändern' : 'Einsatzdaten ändern' ?></summary>
        <div class="pad stack">
            <form method="post" class="number-form">
                <?= csrfField() ?>
                <div class="field">
                    <label for="einsatznummer">Einsatznummer</label>
                    <input type="text" id="einsatznummer" name="einsatznummer" value="<?= $e($einsatz['einsatznummer']) ?>" required>
                </div>
                <button type="submit" class="btn" name="einsatznummer_aktualisieren">Nummer speichern</button>
            </form>
            <?php if (!$einsatz_abgeschlossen): $hasPosition = is_numeric($einsatz['gps_lat']) && is_numeric($einsatz['gps_lng']); ?>
            <form method="post" class="stack edit-form" id="operation-form" data-latitude="<?= $hasPosition ? $e($einsatz['gps_lat']) : '' ?>" data-longitude="<?= $hasPosition ? $e($einsatz['gps_lng']) : '' ?>">
                <?= csrfField() ?>
                <input type="hidden" name="gps_lat" value="">
                <input type="hidden" name="gps_lng" value="">
                <input type="hidden" name="einsatzdaten_aktualisieren" value="1">
                <div class="field">
                    <label for="einsatzart">Art des Einsatzes</label>
                    <select id="einsatzart" name="einsatzart" autocomplete="off" required>
                        <?php foreach (array_unique(array_merge(Einsatz::ARTEN, array_filter([$einsatz['einsatzart']]))) as $art): ?>
                        <option value="<?= $e($art) ?>"<?= $art === $einsatz['einsatzart'] ? ' selected' : '' ?>><?= $e(ucfirst($art)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="adresse">Einsatzort</label>
                    <input type="text" id="adresse" name="adresse" value="<?= $e($einsatz['adresse']) ?>" pattern=".*\S.*" title="Adresse oder Beschreibung des Ortes" autocomplete="off" required>
                    <?php if ($hasPosition): ?><div><button type="button" class="btn btn-small" id="address-from-position">Aus Koordinaten ermitteln</button></div><?php endif; ?>
                </div>
                <label class="check"><input type="checkbox" id="move-position" autocomplete="off"> Auch den Punkt auf der Karte auf diese Adresse setzen</label>
                <p class="hint" id="operation-status" role="status" hidden></p>
                <p class="note note-stop message" id="operation-message" role="alert" hidden></p>
                <div><button type="submit" class="btn">Art und Ort speichern</button></div>
                <p class="hint">Jede Änderung steht mit altem und neuem Wert im Protokoll.</p>
            </form>
            <form method="post" class="stack">
                <?= csrfField() ?>
                <div class="field" role="group" aria-labelledby="present-label">
                    <span class="label" id="present-label">Anwesendes Personal</span>
                    <div class="chips">
                        <?php foreach ($personal_gesamt as $p): ?>
                        <label class="chip">
                            <input type="checkbox" name="personal[]" value="<?= (int)$p['id'] ?>"<?= isset($anwesendMap[$p['id']]) ? ' checked' : '' ?>>
                            <span><?= $e($personName($p)) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="hint">Wer hier ausgewählt ist, steht bei den Drohnen als Pilot und Co-Pilot zur Auswahl.</p>
                </div>
                <div><button type="submit" class="btn" name="personal_aktualisieren">Personal speichern</button></div>
            </form>
            <?php endif; ?>
        </div>
    </details>

    <div class="stack">
        <div class="actions">
            <button type="button" class="btn" data-action="pdf" data-einsatz-id="<?= $einsatz_id ?>">PDF erstellen</button>
            <?php if (!$einsatz_abgeschlossen): ?>
            <button type="button" class="btn btn-danger" data-action="complete" data-einsatz-id="<?= $einsatz_id ?>">Einsatz abschließen</button>
            <?php endif; ?>
        </div>
        <p class="note note-stop message" id="page-message" role="alert" hidden></p>
    </div>
    <p class="visually-hidden" id="announcer" role="status"></p>
</main>
<?php if (!$einsatz_abgeschlossen): // Filled on wide screens, see dokumentation_side.js ?>
<aside id="side-column" aria-label="Lage und Einsatzdaten"></aside>
<nav class="side-bar" id="side-bar" aria-label="Rechte Seite">
    <button type="button" id="side-toggle" aria-expanded="true" aria-controls="side-column"><i aria-hidden="true"></i><span>Einklappen</span></button>
    <?php if ($uavBosActive): ?><button type="button" data-section="live"<?= $missionLinked ? '' : ' hidden' ?>><?= icon('map') ?><span>Lage</span></button><?php endif; ?>
    <button type="button" data-section="streams"><?= icon('play') ?><span>Streams</span></button>
    <button type="button" data-section="monitor"><?= icon('screen') ?><span>Monitor</span></button>
    <?php if ($uavBosActive): ?><button type="button" data-section="uavbos"><?= icon('drone') ?><span>UAV-BOS</span></button><?php endif; ?>
    <button type="button" data-section="edit-operation"><?= icon('settings') ?><span>Einsatz</span></button>
</nav>
<?php endif; ?>
</div>
<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
<?php if ($uavBosActive): ?><script src="<?= getVersionedAsset('js/live_map.js') ?>"></script><?php endif; ?>

<?php if (!$einsatz_abgeschlossen): ?><script src="<?= getVersionedAsset('js/dokumentation_side.js') ?>"></script><?php endif; ?>
<script src="<?= getVersionedAsset('js/dokumentation.js') ?>"></script>
<?php if (!$einsatz_abgeschlossen && FlightTimeService::isEnabled()): ?><script src="<?= getVersionedAsset('js/flugzeit.js') ?>"></script><?php endif; ?>
<?php if (!$einsatz_abgeschlossen): ?>
<script src="<?= getVersionedAsset('js/streams.js') ?>"></script>
<script src="<?= getVersionedAsset('js/dokumentation_streams.js') ?>"></script>
<script src="<?= getVersionedAsset('js/copy_link.js') ?>"></script>
<script src="<?= getVersionedAsset('js/dokumentation_monitor.js') ?>"></script>
<script src="<?= getVersionedAsset('js/address.js') ?>"></script>
<script src="<?= getVersionedAsset('js/dokumentation_edit.js') ?>"></script>
<?php endif; ?>
</body>
</html>
