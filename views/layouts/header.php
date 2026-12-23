<?php
// Load bootstrap for compatibility
if (!defined('BOOTSTRAP_LOADED')) {
    require_once dirname(__DIR__, 2) . '/bootstrap.php';
    define('BOOTSTRAP_LOADED', true);
}

if (!isset($config)) {
    $configPath = dirname(__DIR__, 2) . '/config/config.php';
    if (file_exists($configPath)) {
        $config = include $configPath;
    } else {
        $config = [];
    }
}

$currentVersion = defined('APP_VERSION') ? APP_VERSION : '1.0.0';
$versionUpdate = checkForNewVersion($currentVersion, $config);

require_once dirname(__DIR__, 2) . '/includes/icons.php';

$inUpdater = strpos($_SERVER['SCRIPT_NAME'] ?? '', '/updater/') !== false;
$currentPage = $inUpdater ? 'admin' : (string)($_GET['page'] ?? 'index');
$hasLogo = !empty($config['logo_path']) && file_exists(dirname(__DIR__, 2) . '/' . ltrim($config['logo_path'], '/'));
$logoUrl = $inUpdater ? '../public/logo.php' : getLogoUrl();
$unitName = htmlspecialchars($config['navigation_title'] ?? '', ENT_QUOTES, 'UTF-8');

// Setup, read-only view, monitor and public pages have no navigation
$showNav = !empty($config) && !in_array($currentPage, ['setup', 'read_only', 'lagemonitor', 'login'], true) && isAuthenticated();
$navIsAdmin = $showNav && isAdminAuthenticated();

$navLatest = null;
if ($showNav) {
    try {
        $latestId = (new \App\Models\Einsatz())->getLastId();
        $navLatest = $latestId ? (new \App\Models\Einsatz())->find($latestId) : null;
    } catch (\Throwable $e) {
        $navLatest = null; // The navigation must also work without a database
    }
}

/**
 * One entry of the navigation
 * @param array $pages Pages on which the entry is marked as current (first one is the target)
 */
$navItem = function (array $pages, string $icon, string $label, string $query = '', string $dot = '', bool $markCurrent = true) use ($currentPage): string {
    $current = $markCurrent && in_array($currentPage, $pages, true) ? ' aria-current="page"' : '';
    return '<a class="nav-item" href="/public/index.php?page=' . $pages[0] . $query . '"' . $current . '>' . icon($icon)
        . '<span>' . $label . '</span>' . ($dot !== '' ? '<i class="dot" title="' . $dot . '"></i>' : '') . '</a>';
};

echo iconSprite();
if (!$showNav): ?>
<header class="topbar">
    <div class="brand">
        <?php if ($hasLogo): ?><img src="<?= htmlspecialchars($logoUrl) ?>" alt=""><?php endif; ?>
        <span><b>Einsatztagebuch</b><span><?= $unitName ?></span></span>
    </div>
    <button type="button" class="btn btn-small" data-theme-toggle><span>Dunkle Ansicht</span></button>
</header>
<?php else:
    // An older operation belongs to the list, not to the entry of the latest one
    $showsOlder = $currentPage === 'dokumentation' && $navLatest && (int)($_GET['einsatz_id'] ?? 0) !== (int)$navLatest['id'];
    $navMain = $navItem(['index'], 'home', 'Start');
    if ($navLatest) {
        $navMain .= $navItem(['dokumentation'], 'drone', 'Einsatz', '&einsatz_id=' . (int)$navLatest['id'], empty($navLatest['endzeit']) ? 'Einsatz läuft' : '', !$showsOlder);
    }
    $navMain .= $navItem(['neuer_einsatz'], 'plus', 'Neu');
    if ($navIsAdmin) {
        $navMain .= $navItem($showsOlder ? ['einsatzliste', 'dokumentation'] : ['einsatzliste'], 'list', 'Einsätze');
    }
    $otherApp = trim($config['dashboard_url'] ?? '') ?: trim($config['dashboard_api_url'] ?? '');
    if (!preg_match('#^https?://#i', $otherApp)) {
        $otherApp = '';
    }

    ob_start();
    if ($navIsAdmin): ?>
        <?= $navItem(['personal'], 'user', 'Personal') ?>
        <?= $navItem(['drohnen'], 'drone', 'Drohnen') ?>
        <?= $navItem(['admin'], 'settings', 'Verwaltung') ?>
    <?php endif; ?>
    <?= $navItem(['lagemonitor'], 'screen', 'Lagemonitor') ?>
    <div class="nav-sep"></div>
    <?php if ($versionUpdate): ?>
        <a class="nav-item" href="<?= $navIsAdmin ? '/updater/updater_page.php' : htmlspecialchars($versionUpdate['url']) ?>"<?= $navIsAdmin ? '' : ' target="_blank" rel="noopener noreferrer"' ?>><?= icon('bell') ?><span>Version <?= htmlspecialchars($versionUpdate['new_version']) ?> verfügbar</span><i class="dot"></i></a>
    <?php endif; ?>
    <button type="button" class="nav-item" data-theme-toggle><?= icon('theme') ?><span>Dunkle Ansicht</span></button>
    <a class="nav-item" href="https://github.com/denni95112/drohnen-einsatztagebuch/wiki" target="_blank" rel="noopener noreferrer"><?= icon('help') ?><span>Hilfe</span></a>
    <?= $navItem(['about', 'changelog'], 'info', 'Über die App') ?>
    <a class="nav-item" href="/api/v1/auth/logout"><?= icon('logout') ?><span>Abmelden</span></a>
    <?php if ($otherApp !== ''): ?>
        <div class="nav-sep"></div>
        <a class="nav-item" href="<?= htmlspecialchars($otherApp) ?>"><?= icon('swap') ?><span>Flug- und Dienstbuch</span></a>
    <?php endif;
    $navMore = ob_get_clean(); ?>
<script>document.body.classList.add('has-nav');</script>
<nav class="rail" aria-label="Hauptmenü">
    <a class="brand" href="/public/index.php?page=index">
        <?php if ($hasLogo): ?><img src="<?= htmlspecialchars($logoUrl) ?>" alt=""><?php endif; ?>
        <span><b>Einsatztagebuch</b><span><?= $unitName ?></span></span>
    </a>
    <?= $navMain . $navMore ?>
</nav>
<div class="more" id="more-menu"><nav class="more-panel" aria-label="Weitere Seiten"><?= $navMore ?></nav></div>
<nav class="tabs" aria-label="Hauptmenü">
    <?= $navMain ?>
    <button type="button" class="nav-item" data-more-toggle aria-expanded="false"><?= icon('more') ?><span>Mehr</span><?php if ($versionUpdate): ?><i class="dot"></i><?php endif; ?></button>
</nav>
<?php endif; ?>
