<?php
/**
 * Security headers
 */
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('X-XSS-Protection: 1; mode=block');

/**
 * @param string $frames Sources of embedded pages, live streams come from other servers
 */
function contentSecurityPolicy(string $frames = "'self'"): string {
    return "Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; font-src 'self' data:; connect-src 'self' https://api.github.com https://nominatim.openstreetmap.org; frame-src {$frames};";
}

// Only add CSP if not already set
if (!headers_sent() && !isset($GLOBALS['csp_set'])) {
    header(contentSecurityPolicy());
    $GLOBALS['csp_set'] = true;
}
