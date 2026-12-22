<?php
/**
 * Einsatzliste page view
 */
require_once dirname(__DIR__, 2) . '/bootstrap.php';

use App\Services\AuthService;
use App\Models\Einsatz;

AuthService::requireAdminAuth();

$config = include dirname(__DIR__, 2) . '/config/config.php';

$einsatzModel = new Einsatz();
$einsaetze = $einsatzModel->getAllWithPersonal();
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Einsätze - Einsatztagebuch</title>
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('css/einsatzliste.css') ?>">
    <script src="<?= getVersionedAsset('js/einsatzliste.js') ?>" defer></script>
</head>
<body>
<?php include dirname(__DIR__) . '/layouts/header.php'; ?>
<main>
    <div class="page-title">
        <div>
            <h1>Einsätze</h1>
            <p class="sub" id="operation-count" aria-live="polite"><?= count($einsaetze) === 1 ? '1 Einsatz' : count($einsaetze) . ' Einsätze' ?></p>
        </div>
        <a href="/public/index.php?page=neuer_einsatz" class="btn btn-primary">Neuen Einsatz starten</a>
    </div>

    <?php if (!$einsaetze): ?>
        <p class="card empty">Noch kein Einsatz dokumentiert.</p>
    <?php else: ?>
    <div class="toolbar">
        <input type="search" class="search" id="operation-search" placeholder="Nummer, Art oder Ort suchen" aria-label="Einsätze durchsuchen" autocomplete="off">
        <select id="operation-sort" aria-label="Sortieren">
            <option value="start desc">Neueste zuerst</option>
            <option value="start asc">Älteste zuerst</option>
            <option value="ende desc">Ende, neueste zuerst</option>
            <option value="ende asc">Ende, älteste zuerst</option>
            <option value="nummer asc">Einsatznummer aufsteigend</option>
            <option value="nummer desc">Einsatznummer absteigend</option>
            <option value="ort asc">Ort A bis Z</option>
            <option value="ort desc">Ort Z bis A</option>
        </select>
    </div>
    <div class="card table-wrap">
        <table id="einsatzTabelle" class="cards">
            <thead>
                <tr>
                    <th aria-sort="none"><button type="button" data-sort="nummer">Nummer</button></th>
                    <th aria-sort="none"><button type="button" data-sort="ort">Einsatz</button></th>
                    <th aria-sort="descending"><button type="button" data-sort="start">Beginn</button></th>
                    <th aria-sort="none"><button type="button" data-sort="ende">Ende</button></th>
                    <th>Dauer</th>
                    <th><span class="visually-hidden">Aktionen</span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($einsaetze as $einsatz): ?>
                <tr data-nummer="<?= htmlspecialchars($einsatz['einsatznummer']) ?>" data-ort="<?= htmlspecialchars($einsatz['adresse']) ?>" data-start="<?= htmlspecialchars($einsatz['startzeit']) ?>" data-ende="<?= htmlspecialchars($einsatz['endzeit'] ?? '') ?>">
                    <td data-label="Nummer"><span class="num"><?= htmlspecialchars($einsatz['einsatznummer']) ?></span></td>
                    <td class="what"><strong><?= htmlspecialchars(ucfirst($einsatz['einsatzart'])) ?></strong><span class="sub"><?= htmlspecialchars($einsatz['adresse']) ?></span></td>
                    <td data-label="Beginn"><span class="num"><?= date('d.m.Y, H:i', strtotime($einsatz['startzeit'])) ?></span></td>
                    <?php if (empty($einsatz['endzeit'])): ?>
                    <td data-label="Ende"><span class="state state-air">Läuft</span></td>
                    <td data-label="Dauer"><span class="num"><?= $formatDauer($einsatz['startzeit'], date('Y-m-d H:i:s')) ?></span></td>
                    <?php else: ?>
                    <td data-label="Ende"><span class="num"><?= date('d.m.Y, H:i', strtotime($einsatz['endzeit'])) ?></span></td>
                    <td data-label="Dauer"><span class="num"><?= $formatDauer($einsatz['startzeit'], $einsatz['endzeit']) ?></span></td>
                    <?php endif; ?>
                    <td>
                        <div class="actions">
                            <a href="/public/index.php?page=dokumentation&amp;einsatz_id=<?= (int)$einsatz['id'] ?>" class="btn btn-small" aria-label="Einsatz <?= htmlspecialchars($einsatz['einsatznummer']) ?> öffnen">Öffnen</a>
                            <a href="/api/v1/einsatz/<?= (int)$einsatz['id'] ?>/pdf" class="btn btn-small" aria-label="PDF zu Einsatz <?= htmlspecialchars($einsatz['einsatznummer']) ?> herunterladen"><?= icon('download') ?>PDF</a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="empty" id="no-match" hidden>Kein Einsatz passt zu dieser Suche.</p>
    </div>
    <?php endif; ?>
</main>
<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
</body>
</html>
