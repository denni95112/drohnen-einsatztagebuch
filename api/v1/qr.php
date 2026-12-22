<?php
/**
 * QR Code generation endpoint
 */
require_once dirname(__DIR__, 2) . '/app/autoload.php';

use App\Services\QRCodeService;
use App\Middleware\AuthMiddleware;

AuthMiddleware::handle();

if (!isset($_GET['data'])) {
    http_response_code(400);
    die("Keine Daten übergeben.");
}

$url = (string)$_GET['data'];
QRCodeService::generate($url);
