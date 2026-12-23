<?php
/**
 * Index page view
 */
$laeuft = $aktueller && empty($aktueller['endzeit']);
$readToken = $laeuft ? \App\Services\ReadTokenService::getToken($aktueller['id']) : '';
$readUrl = $readToken !== '' ? \App\Services\QRCodeService::generateReadOnlyUrl((int)$aktueller['id']) : '';
$monitorUrl = $laeuft ? \App\Services\MonitorService::getUrl((int)$aktueller['id']) : '';
$anzahlText = $anzahlEintraege === 1 ? '1 Protokolleintrag' : $anzahlEintraege . ' Protokolleinträge';
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Start - Einsatztagebuch</title>
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('css/index.css') ?>">
    <script src="<?= getVersionedAsset('js/copy_link.js') ?>" defer></script>
    <script src="<?= getVersionedAsset('js/index.js') ?>" defer></script>
</head>
<body>
<?php include dirname(__DIR__) . '/layouts/header.php'; ?>
<main>
    <div class="page-title">
        <h1>Einsatztagebuch</h1>
        <a href="/public/index.php?page=neuer_einsatz" class="btn btn-primary btn-big">Neuen Einsatz starten</a>
    </div>

    <?php // With a running operation the mission belongs to it, it is chosen there ?>
    <?php if (!$laeuft && \App\Services\UavBosApiService::isEnabled()): ?>
        <div class="missions" id="missions" aria-live="polite" hidden></div>
    <?php endif; ?>

    <?php if (!$aktueller): ?>
        <section class="card pad prose">
            <h2>Noch kein Einsatz</h2>
            <?php if ($isAdmin): ?>
                <p>Lege zuerst euer <a href="/public/index.php?page=personal">Personal</a> und eure <a href="/public/index.php?page=drohnen">Drohnen</a> an. Danach kannst du den ersten Einsatz starten.</p>
            <?php else: ?>
                <p>Sobald du einen Einsatz startest, findest du ihn hier. Personal und Drohnen legt ein Admin an.</p>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <section class="card pad current <?= $laeuft ? 'running' : '' ?>" id="current-operation">
            <div>
                <p class="current-label"><?= $laeuft ? 'Einsatz läuft' : 'Letzter Einsatz' ?></p>
                <h2><?= htmlspecialchars(ucfirst($aktueller['einsatzart']) . ', ' . $aktueller['adresse']) ?></h2>
                <p>
                    <?php if ($laeuft): ?>
                        Seit <?= date('d.m.Y, H:i', strtotime($aktueller['startzeit'])) ?> Uhr, <?= $anzahlText ?>
                    <?php else: ?>
                        <?= date('d.m.Y, H:i', strtotime($aktueller['startzeit'])) ?> Uhr, Dauer <?= $formatDauer($aktueller['startzeit'], $aktueller['endzeit']) ?>, <?= $anzahlText ?>
                    <?php endif; ?>
                </p>
            </div>
            <?php if ($laeuft): ?>
                <span class="clock" role="timer" aria-label="Einsatzdauer" data-since="<?= strtotime($aktueller['startzeit']) * 1000 ?>"></span>
            <?php endif; ?>
            <a href="/public/index.php?page=dokumentation&amp;einsatz_id=<?= (int)$aktueller['id'] ?>" class="btn <?= $laeuft ? 'btn-primary' : '' ?>">Öffnen</a>
        </section>

        <?php if ($readUrl !== ''): ?>
        <section class="card pad share">
            <img class="qr" src="/api/v1/qr?data=<?= urlencode($readUrl) ?>" width="176" height="176" alt="QR-Code für den Lese-Modus">
            <div class="stack">
                <div>
                    <h2>Mitlesen ohne Anmeldung</h2>
                    <p class="sub">Der QR-Code öffnet nur diesen Einsatz und erlaubt keine Änderungen. Er funktioniert nur, bis du den Einsatz abschließt.</p>
                </div>
                <input type="text" id="read-link" value="<?= htmlspecialchars($readUrl) ?>" readonly aria-label="Link zum Lese-Modus">
                <div class="actions">
                    <button type="button" class="btn" id="copy-read-link">Link kopieren</button>
                    <a class="btn" href="<?= htmlspecialchars($readUrl) ?>">Lese-Modus öffnen</a>
                </div>
                <p class="hint" id="copy-status" role="status" hidden></p>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($monitorUrl !== ''): ?>
        <section class="card pad share">
            <img class="qr" src="/api/v1/qr?data=<?= urlencode($monitorUrl) ?>" width="176" height="176" alt="QR-Code für den Lagemonitor">
            <div class="stack">
                <div>
                    <h2>Lagemonitor teilen</h2>
                    <p class="sub">Karte, Drohnen, Wetter und Protokoll auf einer Seite, zum Beispiel für den Einsatzleitwagen.</p>
                </div>
                <p class="note note-air">Dieser Link zeigt ohne Anmeldung auch die Live-Positionen eurer Drohnen. Er funktioniert nur, bis du den Einsatz abschließt. Was er zeigt, stellst du im Einsatz unter „Lagemonitor“ ein.</p>
                <input type="text" id="monitor-link" value="<?= htmlspecialchars($monitorUrl) ?>" readonly aria-label="Link zum Lagemonitor">
                <div class="actions">
                    <button type="button" class="btn" id="copy-monitor-link">Link kopieren</button>
                    <a class="btn" href="<?= htmlspecialchars($monitorUrl) ?>">Lagemonitor öffnen</a>
                </div>
                <p class="hint" id="copy-monitor-status" role="status" hidden></p>
            </div>
        </section>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($fruehereEinsaetze): ?>
        <section class="card list" aria-labelledby="earlier-title">
            <div class="list-head"><h2 id="earlier-title">Frühere Einsätze</h2><a href="/public/index.php?page=einsatzliste">Alle Einsätze</a></div>
            <?php foreach ($fruehereEinsaetze as $einsatz): ?>
            <a class="row earlier" href="/public/index.php?page=dokumentation&amp;einsatz_id=<?= (int)$einsatz['id'] ?>">
                <span class="num"><?= date('d.m.Y', strtotime($einsatz['startzeit'])) ?></span>
                <span><strong><?= htmlspecialchars(ucfirst($einsatz['einsatzart'])) ?></strong><span class="sub"><?= htmlspecialchars($einsatz['adresse']) ?></span></span>
                <?php if (empty($einsatz['endzeit'])): ?>
                    <span class="state state-air">Läuft</span>
                <?php else: ?>
                    <span class="num"><?= $formatDauer($einsatz['startzeit'], $einsatz['endzeit']) ?></span>
                <?php endif; ?>
            </a>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</main>
<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
</body>
</html>
