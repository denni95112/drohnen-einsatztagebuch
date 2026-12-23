<?php
/**
 * Personal page view
 */
require_once dirname(__DIR__, 2) . '/bootstrap.php';

use App\Services\AuthService;
use App\Services\DashboardApiService;
use App\Models\Personal;

AuthService::requireAdminAuth();
requireCSRFToken();

$config = include dirname(__DIR__, 2) . '/config/config.php';
$dashboardApiManaged = DashboardApiService::isApiEnabled();
$dashboardEnabled = $dashboardApiManaged || !empty($config['path_to_dashboard_db']);

$personalModel = new Personal();

try {
    if ($dashboardApiManaged) {
        $personal = DashboardApiService::getPilots();
        $edit_personal = null;
    } else {
    if (isset($_POST['add'])) {
        $vorname = $_POST['vorname'] ?? '';
        $nachname = $_POST['nachname'] ?? '';
        $dashboard_id = $_POST['dashboard_id'] ?? null;

        if($dashboard_id === '' || $dashboard_id === null){
            $dashboard_id = null;
        } else {
            $dashboard_id = intval($dashboard_id);
        }

        $personalModel->create([
            'vorname' => $vorname,
            'nachname' => $nachname,
            'dashboard_id' => $dashboard_id
        ]);
        header("Location: /public/index.php?page=personal");
        exit;
    }

    if (isset($_POST['delete'])) {
        $personalModel->delete((int)$_POST['delete']);
        header("Location: /public/index.php?page=personal");
        exit;
    }

    $edit_personal = null;
    if (isset($_GET['edit'])) {
        $edit_personal = $personalModel->find($_GET['edit']);
    }

    if (isset($_POST['update'])) {
        $vorname = $_POST['vorname'] ?? '';
        $nachname = $_POST['nachname'] ?? '';
        $dashboard_id = $_POST['dashboard_id'] ?? null;
        $id = $_POST['id'] ?? null;

        if(empty($id) || empty($vorname) || empty($nachname)){
            echo "Fehler: ID, Vorname oder Nachname fehlen!"; exit;
        }

        if($dashboard_id === '' || $dashboard_id === null){
            $dashboard_id = null;
        } else {
            $dashboard_id = intval($dashboard_id);
        }

        $personalModel->update($id, [
            'vorname' => $vorname,
            'nachname' => $nachname,
            'dashboard_id' => $dashboard_id
        ]);
        header("Location: /public/index.php?page=personal");
        exit;
    }

    $personal = $personalModel->getAllOrdered();
    }

} catch (PDOException $e) {
    echo "<pre>Datenbankfehler: " . $e->getMessage() . "</pre>";
    exit;
} catch (Exception $e) {
    echo "<pre>Allgemeiner Fehler: " . $e->getMessage() . "</pre>";
    exit;
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Personal - Einsatztagebuch</title>
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
    <link rel="stylesheet" href="<?= getVersionedAsset('css/personal.css') ?>">
</head>
<body>
<?php include dirname(__DIR__) . '/layouts/header.php'; ?>
<main>
    <div class="page-title">
        <div>
            <h1>Personal</h1>
            <p class="sub"><?= count($personal) === 1 ? '1 Person' : count($personal) . ' Personen' ?></p>
        </div>
        <?php if (!$dashboardApiManaged): ?>
        <button type="button" class="btn btn-primary" id="open-form">Person anlegen</button>
        <?php endif; ?>
    </div>

    <?php if ($dashboardApiManaged): ?>
    <p class="note">Das Personal kommt aus dem Flug- und Dienstbuch. Ändern kannst du es nur dort unter „Piloten“.</p>
    <?php endif; ?>

    <div class="card list" id="personal-liste">
        <?php foreach ($personal as $p):
            $name = trim($p['vorname'] . ' ' . $p['nachname']); ?>
        <div class="row manage-row">
            <div>
                <strong><?= htmlspecialchars($name) ?></strong>
                <p class="sub">ID <?= (int)$p['id'] ?><?php if ($dashboardEnabled && !$dashboardApiManaged): ?>, <?= ($p['dashboard_id'] ?? '') === '' ? 'ohne ID im Flug- und Dienstbuch' : 'im Flug- und Dienstbuch ID ' . (int)$p['dashboard_id'] ?><?php endif; ?></p>
            </div>
            <?php if (!$dashboardApiManaged): ?>
            <div class="actions">
                <a href="/public/index.php?page=personal&amp;edit=<?= (int)$p['id'] ?>" class="btn btn-small" aria-label="Bearbeiten: <?= htmlspecialchars($name) ?>">Bearbeiten</a>
                <form method="post" action="/public/index.php?page=personal" onsubmit="return confirm(<?= htmlspecialchars(json_encode($name . ' wirklich löschen?')) ?>)">
                    <?= csrfField() ?>
                    <button type="submit" name="delete" value="<?= (int)$p['id'] ?>" class="btn btn-small btn-danger" aria-label="Löschen: <?= htmlspecialchars($name) ?>">Löschen</button>
                </form>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php if (!$personal): ?>
        <p class="empty"><?= $dashboardApiManaged
            ? 'Vom Flug- und Dienstbuch kam kein Personal. Prüfe, ob es erreichbar ist und dort Piloten angelegt sind.'
            : 'Noch niemand angelegt. Lege zuerst die Personen an, die Einsätze führen, dokumentieren und fliegen.' ?></p>
        <?php endif; ?>
    </div>
</main>

<?php if (!$dashboardApiManaged): ?>
<div class="modal" id="edit-modal" role="dialog" aria-modal="true" aria-labelledby="edit-title" data-editing="<?= $edit_personal ? '1' : '0' ?>">
    <form class="modal-content" method="post" action="/public/index.php?page=personal">
        <button type="button" class="modal-close" data-close aria-label="Schließen">&times;</button>
        <h2 id="edit-title"><?= $edit_personal ? 'Person bearbeiten' : 'Person anlegen' ?></h2>
        <?= csrfField() ?>
        <input type="hidden" name="id" value="<?= htmlspecialchars($edit_personal['id'] ?? '') ?>">
        <div class="cols">
            <div class="field">
                <label for="vorname">Vorname</label>
                <input type="text" id="vorname" name="vorname" required autocomplete="off" value="<?= htmlspecialchars($edit_personal['vorname'] ?? '') ?>">
            </div>
            <div class="field">
                <label for="nachname">Nachname</label>
                <input type="text" id="nachname" name="nachname" required autocomplete="off" value="<?= htmlspecialchars($edit_personal['nachname'] ?? '') ?>">
            </div>
        </div>
        <div class="field">
            <label for="dashboard_id">ID im Flug- und Dienstbuch<?= $dashboardEnabled ? '' : ' (optional)' ?></label>
            <input type="number" id="dashboard_id" name="dashboard_id" min="1" inputmode="numeric"<?= $dashboardEnabled ? ' required' : '' ?> value="<?= htmlspecialchars($edit_personal['dashboard_id'] ?? '') ?>">
            <p class="hint"><?= $dashboardEnabled ? 'Unter dieser ID werden die Flüge der Person im Flug- und Dienstbuch eingetragen.' : 'Nur nötig, wenn Flüge ins Flug- und Dienstbuch übertragen werden.' ?></p>
        </div>
        <?php if ($edit_personal): ?>
        <button type="submit" name="update" class="btn btn-primary btn-big">Änderungen speichern</button>
        <?php else: ?>
        <button type="submit" name="add" class="btn btn-primary btn-big">Person anlegen</button>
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
        if (editing) { window.location.href = '/public/index.php?page=personal'; return; }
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
