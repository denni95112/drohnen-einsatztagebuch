<footer class="site-footer">
    <span>Version <?= defined('APP_VERSION') ? APP_VERSION : '1.0.0' ?><?php if (!empty($config)): // Before the setup every page leads back to it ?>, <a href="/public/index.php?page=changelog">Changelog</a><?php endif; ?></span>
    <span>MIT License, erstellt von <a href="https://github.com/denni95112">Dennis Bögner</a></span>
    <?php if (!empty($config)): ?><a href="/public/index.php?page=about">Über die App</a><?php endif; ?>
    <a href="https://open-drone-tools.de/">open-drone-tools.de</a>
    <a href="https://github.com/denni95112/drohnen-einsatztagebuch">GitHub</a>
    <?php include dirname(__DIR__, 2) . '/includes/buy_me_a_coffee.php'; ?>
</footer>
