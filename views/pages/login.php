<?php
/**
 * Login page view
 */
require_once dirname(__DIR__, 2) . '/bootstrap.php';

require_once dirname(__DIR__, 2) . '/includes/icons.php';

use App\Services\AuthService;

$error = '';

if (isAuthenticated()) {
    header('Location: /public/index.php?page=index');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = $_POST['password'] ?? '';
    
    if (AuthService::login($password)) {
        header('Location: /public/index.php?page=index');
        exit();
    } else {
        $error = AuthService::isLoginBlocked()
            ? 'Zu viele fehlgeschlagene Anmeldeversuche. Bitte versuch es in 15 Minuten noch einmal.'
            : 'Falsches Passwort. Bitte versuch es noch einmal.';
    }
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Anmelden - <?= htmlspecialchars($config['navigation_title'] ?? 'Einsatztagebuch') ?></title>
    <?php include dirname(__DIR__) . '/layouts/head.php'; ?>
</head>
<body>
<?= iconSprite() ?>
<main class="solo">
    <form method="post" action="/public/index.php?page=login" class="solo-box">
        <?php if (!empty($config['logo_path']) && file_exists(dirname(__DIR__, 2) . '/' . $config['logo_path'])): ?>
            <img src="<?= htmlspecialchars(getLogoUrl()) ?>" alt="" class="logo">
        <?php else: ?>
            <svg class="mark" aria-hidden="true"><use href="#i-drone"/></svg>
        <?php endif; ?>
        <div>
            <h1>Einsatztagebuch</h1>
            <p class="sub"><?= htmlspecialchars($config['navigation_title'] ?? '') ?></p>
        </div>
        <?php if ($error): ?>
            <p class="error-message" role="alert"><?= htmlspecialchars($error) ?></p>
        <?php endif; ?>
        <div class="field">
            <label for="password">Passwort</label>
            <input type="password" id="password" name="password" autocomplete="current-password" required autofocus>
        </div>
        <button type="submit" class="btn btn-primary btn-big">Anmelden</button>
        <p class="hint">Du bleibst auf diesem Gerät 30 Tage angemeldet.</p>
    </form>
</main>
<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
</body>
</html>
