<?php
/**
 * Changelog page view
 */
require_once dirname(__DIR__, 2) . '/bootstrap.php';

use App\Services\AuthService;

AuthService::requireAuth();

$config = include dirname(__DIR__, 2) . '/config/config.php';
if (isset($config['timezone'])) {
    date_default_timezone_set($config['timezone']);
}

require_once dirname(__DIR__, 2) . '/includes/changelog_data.php';
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Changelog - Einsatztagebuch</title>
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('css/changelog.css') ?>">
</head>
<body>
    <?php include dirname(__DIR__) . '/layouts/header.php'; ?>
    <main>
        <div>
            <h1>Changelog</h1>
            <p class="sub">Alle Änderungen der App. Installiert ist Version <?= htmlspecialchars(APP_VERSION) ?>.</p>
        </div>

        <?php foreach ($changelog as $entry): ?>
            <section class="card">
                <div class="list-head">
                    <h2>Version <?= htmlspecialchars($entry['version']) ?></h2>
                    <span class="sub"><?= htmlspecialchars(date('d.m.Y', strtotime($entry['date']))) ?></span>
                </div>
                <?php foreach (['new_features' => 'Neu', 'changes' => 'Geändert', 'bugfixes' => 'Behoben'] as $key => $title): ?>
                    <?php if (!empty($entry[$key])): ?>
                        <div class="pad">
                            <h3><?= $title ?></h3>
                            <ul>
                                <?php foreach ($entry[$key] as $item): ?>
                                    <li><?= htmlspecialchars($item) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if (empty($entry['new_features']) && empty($entry['changes']) && empty($entry['bugfixes'])): ?>
                    <p class="pad sub">Für diese Version sind keine Änderungen eingetragen.</p>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </main>
    <?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
</body>
</html>
