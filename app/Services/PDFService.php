<?php
namespace App\Services;

use App\Models\Einsatz;

/**
 * PDF generation service
 */
class PDFService {
    /**
     * Generate PDF report for operation
     */
    public static function generateReport($einsatzId) {
        $einsatzModel = new Einsatz();
        $einsatz = $einsatzModel->getWithPersonal($einsatzId);
        
        if (!$einsatz) {
            throw new \Exception('Einsatz nicht gefunden');
        }
        
        $personal = $einsatzModel->getPersonnel($einsatzId);
        
        $dokumentationModel = new \App\Models\Dokumentation();
        $dokumentationEntries = $dokumentationModel->getByEinsatzId($einsatzId, 'ASC');
        
        $configPath = dirname(__DIR__, 2) . '/config/config.php';
        $config = include $configPath;
        
        $uavBosData = null;
        $uavBosError = null;
        if (UavBosApiService::isEnabled() && !empty($einsatz['uavbos_mission_id'])) {
            session_write_close(); // the external services can be slow, do not block other requests
            try {
                $uavBosData = self::getUavBosReportData($einsatz['uavbos_mission_id']);
            } catch (\Throwable $e) {
                // The report must not depend on an external service
                $uavBosError = self::sanitizeExternalError($e->getMessage());
            }
        }
        
        $fontCache = self::getFontCache();
        $html = PdfReportTemplate::render($einsatz, $personal, $dokumentationEntries, $config, $uavBosData, $uavBosError, $fontCache !== null);
        
        if (!function_exists('mb_internal_encoding')) {
            throw new \Exception('Die PHP-Erweiterung "mbstring" ist erforderlich für die PDF-Erstellung. Bitte mbstring aktivieren (z. B. unter Linux: php-mbstring installieren).');
        }
        if (!class_exists('DOMImplementation')) {
            throw new \Exception('Die PHP-Erweiterung "dom" (DOM/XML) ist erforderlich für die PDF-Erstellung. Bitte die dom-Erweiterung aktivieren (z. B. unter Linux: php-xml installieren).');
        }
        
        $dompdfAutoload = dirname(__DIR__, 2) . '/lib/dompdf/autoload.inc.php';
        if (!is_file($dompdfAutoload)) {
            throw new \Exception('PDF-Bibliothek (dompdf) ist nicht installiert. Bitte in der Verwaltung unter "Bibliotheken" installieren.');
        }
        require_once $dompdfAutoload;
        
        $options = [
            'defaultFont' => 'DejaVu Sans',
            'isHtml5ParserEnabled' => true,
            'chroot' => [dirname(__DIR__) . '/Resources'],
        ];
        if ($fontCache !== null) {
            $options['fontDir'] = $options['fontCache'] = $fontCache;
        }
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        PdfReportTemplate::addFooter($dompdf, $einsatz, $config);
        
        return $dompdf;
    }
    
    /**
     * Writable folder in which dompdf stores the converted report font. Without one dompdf
     * would fail, so the report then uses the fonts that come with dompdf.
     */
    private static function getFontCache(): ?string {
        foreach ([dirname(__DIR__, 2) . '/cache/pdf-fonts', sys_get_temp_dir() . '/einsatztagebuch-pdf-fonts-' . md5(__DIR__)] as $directory) {
            if ((is_dir($directory) || @mkdir($directory, 0700, true)) && is_writable($directory)) {
                return $directory;
            }
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function getUavBosReportData(string $missionId): array {
        $mission = UavBosApiService::getMission($missionId);
        if ($mission === null) {
            throw new \RuntimeException('UAV-BOS-Mission nicht gefunden oder nicht zugänglich.');
        }

        $devices = UavBosApiService::getMissionDrones($missionId);
        $flightbooks = [];
        $flightbooksError = null;
        try {
            $flightbooks = UavBosApiService::getMissionFlightbooks($missionId);
        } catch (\Throwable $e) {
            // e.g. scope flightbooks:read missing, the other data is still useful
            $flightbooksError = self::sanitizeExternalError($e->getMessage());
        }
        $routeGeoJson = null;
        $routeExportFailed = false;
        $routeErrorDetails = null;
        try {
            $routeGeoJson = UavBosApiService::getMissionTracksGeoJson($missionId);
        } catch (\Throwable $e) {
            $routeExportFailed = true;
            $routeErrorDetails = self::sanitizeExternalError($e->getMessage());
            error_log('UAV-BOS track export failed: ' . $routeErrorDetails);
        }
        $routeMap = $routeGeoJson !== null
            ? LocationIqStaticMapService::renderRouteMap($routeGeoJson)
            : null;
        if ($routeMap === null && $routeErrorDetails === null && LocationIqStaticMapService::isConfigured()) {
            $routeErrorDetails = LocationIqStaticMapService::getLastError();
        }
        $devicesById = [];
        foreach ($devices as $device) {
            // Guest drones have no device record, only the ID of the assignment
            $devicesById[(string) ($device['device']['id'] ?? $device['id'] ?? '')] = $device;
        }

        $deviceStats = [];
        foreach ($devicesById as $deviceId => $device) {
            $deviceFlights = array_values(array_filter($flightbooks, static function (array $flightbook) use ($deviceId): bool {
                return ($flightbook['device']['id'] ?? null) === $deviceId;
            }));
            $duration = array_sum(array_map(static function (array $flightbook): int {
                return (int) ($flightbook['duration_minutes'] ?? 0);
            }, $deviceFlights));
            $starts = array_filter(array_column($deviceFlights, 'started_at'));
            $ends = array_filter(array_column($deviceFlights, 'ended_at'));
            $maxHeight = null;
            if ($starts !== [] && $ends !== []) {
                try {
                    $maxHeight = UavBosApiService::getMaxHeight($deviceId, min($starts), max($ends));
                } catch (\Throwable $e) {
                    error_log('UAV-BOS height export failed: ' . $e->getMessage());
                }
            }
            $deviceStats[$deviceId] = [
                'device' => $device,
                'flight_count' => count($deviceFlights),
                'duration_minutes' => $duration,
                'max_height_m' => $maxHeight,
            ];
        }

        return [
            'mission' => $mission,
            'devices' => $deviceStats,
            'flightbooks' => $flightbooks,
            'flightbooks_error' => $flightbooksError,
            'route_map' => $routeMap,
            'route_export_failed' => $routeExportFailed,
            'route_error_details' => $routeErrorDetails,
            'has_track_data' => $routeGeoJson !== null,
            'total_duration_minutes' => array_sum(array_map(static function (array $flightbook): int {
                return (int) ($flightbook['duration_minutes'] ?? 0);
            }, $flightbooks)),
        ];
    }

    private static function sanitizeExternalError(string $message): string {
        $message = preg_replace('/([?&](?:key|api[_-]?key|token)=)[^&\s]+/i', '$1[redacted]', $message) ?? $message;
        return preg_replace('/\b(?:lic_live_|[A-Za-z0-9_-]{24,})[A-Za-z0-9_-]*\b/', '[redacted]', $message) ?? $message;
    }
}
