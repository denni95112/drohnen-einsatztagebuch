<?php
/**
 * Drohnen page view
 */
require_once dirname(__DIR__, 2) . '/bootstrap.php';

use App\Services\AuthService;
use App\Services\DashboardApiService;
use App\Models\Drohne;

AuthService::requireAdminAuth();
requireCSRFToken();

$drohnenModel = new Drohne();
$dashboardApiManaged = DashboardApiService::isApiEnabled();
$edit_drohne = null;

if ($dashboardApiManaged) {
    $drohnen = DashboardApiService::getDrones();
} else {
    if (isset($_POST['add'])) {
        $drohnenModel->create(['name' => trim($_POST['name'])]);
        header("Location: /public/index.php?page=drohnen");
        exit;
    }
    if (isset($_POST['update'])) {
        $name = trim($_POST['name'] ?? '');
        if ($name !== '') {
            $drohnenModel->update((int)($_POST['id'] ?? 0), ['name' => $name]);
        }
        header("Location: /public/index.php?page=drohnen");
        exit;
    }
    if (isset($_POST['delete'])) {
        $drohnenModel->delete((int)$_POST['delete']);
        header("Location: /public/index.php?page=drohnen");
        exit;
    }
    if (isset($_GET['edit'])) {
        $edit_drohne = $drohnenModel->find((int)$_GET['edit']);
    }
    $drohnen = $drohnenModel->getAllOrdered();
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Drohnen - Einsatztagebuch</title>
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('css/drohnen.css') ?>">
</head>
<body>
<?php include dirname(__DIR__) . '/layouts/header.php'; ?>
<main>
    <div class="page-title">
        <div>
            <h1>Drohnen</h1>
            <p class="sub"><?= count($drohnen) === 1 ? '1 Drohne' : count($drohnen) . ' Drohnen' ?></p>
        </div>
        <?php if (!$dashboardApiManaged): ?>
        <button type="button" class="btn btn-primary" id="open-form">Drohne anlegen</button>
        <?php endif; ?>
    </div>

    <?php if ($dashboardApiManaged): ?>
    <p class="note">Die Drohnen kommen aus dem Flug- und Dienstbuch. Ändern kannst du sie nur dort.</p>
    <?php endif; ?>

    <div class="card list" id="drohnen-liste">
        <?php foreach ($drohnen as $drohne): ?>
        <div class="row manage-row">
            <div>
                <strong><?= htmlspecialchars($drohne['name']) ?></strong>
                <p class="sub">ID <?= (int)$drohne['id'] ?></p>
            </div>
            <?php if (!$dashboardApiManaged): ?>
            <div class="actions">
                <a href="/public/index.php?page=drohnen&amp;edit=<?= (int)$drohne['id'] ?>" class="btn btn-small" aria-label="Bearbeiten: <?= htmlspecialchars($drohne['name']) ?>">Bearbeiten</a>
                <form method="post" action="/public/index.php?page=drohnen" onsubmit="return confirm(<?= htmlspecialchars(json_encode('Drohne ' . $drohne['name'] . ' wirklich löschen?')) ?>)">
                    <?= csrfField() ?>
                    <button type="submit" name="delete" value="<?= (int)$drohne['id'] ?>" class="btn btn-small btn-danger" aria-label="Löschen: <?= htmlspecialchars($drohne['name']) ?>">Löschen</button>
                </form>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php if (!$drohnen): ?>
        <p class="empty"><?= $dashboardApiManaged
            ? 'Vom Flug- und Dienstbuch kamen keine Drohnen. Prüfe, ob es erreichbar ist und dort Drohnen angelegt sind.'
            : 'Noch keine Drohne angelegt. Jede Drohne bekommt im laufenden Einsatz eine eigene Karte.' ?></p>
        <?php endif; ?>
    </div>
</main>

<?php if (!$dashboardApiManaged): ?>
<div class="modal" id="edit-modal" role="dialog" aria-modal="true" aria-labelledby="edit-title" data-editing="<?= $edit_drohne ? '1' : '0' ?>">
    <form class="modal-content" method="post" action="/public/index.php?page=drohnen">
        <button type="button" class="modal-close" data-close aria-label="Schließen">&times;</button>
        <h2 id="edit-title"><?= $edit_drohne ? 'Drohne bearbeiten' : 'Drohne anlegen' ?></h2>
        <?= csrfField() ?>
        <?php if ($edit_drohne): ?><input type="hidden" name="id" value="<?= (int)$edit_drohne['id'] ?>"><?php endif; ?>
        <div class="field">
            <label for="name">Name</label>
            <input type="text" id="name" name="name" required autocomplete="off" value="<?= htmlspecialchars($edit_drohne['name'] ?? '') ?>">
            <p class="hint">Der Name steht in jedem Protokolleintrag dieser Drohne.</p>
        </div>
        <?php if ($edit_drohne): ?>
        <button type="submit" name="update" class="btn btn-primary btn-big">Änderungen speichern</button>
        <?php else: ?>
        <button type="submit" name="add" class="btn btn-primary btn-big">Drohne anlegen</button>
        <?php endif; ?>
        <button type="button" class="btn" data-close>Abbrechen</button>
    </form>
</div>
<script>
(function () {
    const modal = document.getElementById('edit-modal');
    if (!modal) return;
    const editing = modal.dataset.editing === '1';
    const opener = document.getElementById('open-form');
    const close = () => {
        if (editing) { window.location.href = '/public/index.php?page=drohnen'; return; }
        modal.style.display = 'none';
        opener.focus();
    };
    const open = () => {
        modal.style.display = 'block';
        modal.querySelector('input[type="text"]').focus();
    };
    if (opener) opener.addEventListener('click', open);
    modal.addEventListener('click', event => {
        if (event.target === modal || event.target.closest('[data-close]')) close();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && modal.style.display === 'block') close();
    });
    if (editing) open();
})();
</script>
<?php endif; ?>
<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
</body>
</html>
