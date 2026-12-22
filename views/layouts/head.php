<?php
/**
 * Shared part of <head>: design system and light/dark choice.
 * Include it in every page inside <head>, before page-specific styles.
 */
// updater/ is not inside public/
$uiAsset = function (string $path): string {
    if (strpos($_SERVER['SCRIPT_NAME'] ?? '', '/updater/') !== false) {
        return '../public/' . $path . '?v=' . urlencode(APP_VERSION);
    }
    return getVersionedAsset($path);
};
?>
<script>
    // Before the first paint, so that the page does not flash in the wrong theme
    try { const theme = localStorage.getItem('theme'); if (theme) document.documentElement.dataset.theme = theme; } catch (e) { /* follow the device */ }
</script>
<meta name="theme-color" media="(prefers-color-scheme: light)" content="#FFFFFF">
<meta name="theme-color" media="(prefers-color-scheme: dark)" content="#17222A">
<link rel="stylesheet" href="<?= htmlspecialchars($uiAsset('css/ui.css')) ?>">
<script src="<?= htmlspecialchars($uiAsset('js/ui.js')) ?>" defer></script>
