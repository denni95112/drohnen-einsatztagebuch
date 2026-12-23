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
        
        $html = self::buildHTML($einsatz, $personal, $dokumentationEntries, $config, $uavBosData, $uavBosError);
        
        if (!function_exists('mb_internal_encoding')) {
            throw new \Exception('Die PHP-Erweiterung "mbstring" ist erforderlich für die PDF-Erstellung. Bitte mbstring aktivieren (z. B. unter Linux: php-mbstring installieren).');
        }
        if (!class_exists('DOMImplementation')) {
            throw new \Exception('Die PHP-Erweiterung "dom" (DOM/XML) ist erforderlich für die PDF-Erstellung. Bitte die dom-Erweiterung aktivieren (z. B. unter Linux: php-xml installieren).');
        }
        
        $dompdfAutoload = dirname(__DIR__, 2) . '/lib/dompdf/autoload.inc.php';
        if (!is_file($dompdfAutoload)) {
            throw new \Exception('PDF-Bibliothek (dompdf) ist nicht installiert. Bitte in der Administration unter "Bibliotheken" installieren.');
        }
        require_once $dompdfAutoload;
        
        $dompdf = new \Dompdf\Dompdf([
            'defaultFont' => 'DejaVu Sans',
            'isHtml5ParserEnabled' => true,
        ]);
        $dompdf->loadHtml('<meta charset="UTF-8">' . $html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        
        return $dompdf;
    }
    
    /**
     * Build HTML for PDF
     */
    private static function buildHTML($einsatz, $personal, $dokumentation, $config, ?array $uavBosData = null, ?string $uavBosError = null) {
        $esc = function ($value) {
            return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
        };
        $e = function ($key) use ($einsatz, $esc) {
            return $esc($einsatz[$key] ?? '');
        };
        $navTitle = htmlspecialchars((string)($config['navigation_title'] ?? ''), ENT_QUOTES, 'UTF-8');
        $html = '<h1>Einsatzbericht ' . $navTitle . '</h1>';
        $html .= '<p><strong>Einsatznummer:</strong> ' . $e('einsatznummer') . '</p>';
        $html .= '<p><strong>Adresse:</strong> ' . $e('adresse') . '</p>';
        $html .= '<p><strong>GPS-Koordinaten:</strong> ' . $e('gps_lat') . ', ' . $e('gps_lng') . '</p>';
        $html .= '<p><strong>Art des Einsatzes:</strong> ' . $e('einsatzart') . '</p>';
        $html .= '<p><strong>Gruppenführer:</strong> ' . $e('gruppenfuehrer') . '</p>';
        $html .= '<p><strong>Dokumentierende Person:</strong> ' . $e('dokumentierende') . '</p>';
        $html .= '<p><strong>Beginn:</strong> ' . $e('startzeit') . '</p>';
        $html .= '<p><strong>Ende:</strong> ' . $e('endzeit') . '</p>';
        $html .= "<hr>";
        $html .= "<h2>Anwesendes Personal</h2>";
        $html .= "<table width='100%' border='1' cellpadding='5' cellspacing='0'><tr><th>Name</th></tr>";
        
        foreach ($personal as $p) {
            $html .= '<tr><td>' . $esc($p['vorname'] . ' ' . $p['nachname']) . '</td></tr>';
        }
        
        $html .= "</table><hr><h2>Dokumentation</h2>";
        $html .= "<table width='100%' border='1' cellpadding='5' cellspacing='0'><tr><th>#</th><th>Zeitpunkt</th><th>Text</th></tr>";
        
        foreach ($dokumentation as $d) {
            $html .= '<tr><td>' . $esc($d['zeilennummer']) . '</td><td>' . $esc($d['zeitpunkt']) . '</td><td>' . nl2br($esc($d['text'])) . '</td></tr>';
        }
        
        $html .= "</table>";
        if ($uavBosData !== null || $uavBosError !== null) {
            $html .= self::buildUavBosHtml($uavBosData, $uavBosError);
        }
        
        return $html;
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

    private static function buildUavBosHtml(?array $data, ?string $error): string {
        $escape = static function ($value): string {
            return htmlspecialchars((string) ($value ?? '—'), ENT_QUOTES, 'UTF-8');
        };
        $html = '<hr><h2>UAV-BOS Missionsdaten</h2>';
        if ($error !== null) {
            return $html . '<p>UAV-BOS-Daten konnten nicht geladen werden: ' . $escape($error) . '</p>';
        }
        if ($data === null) {
            return $html;
        }

        $mission = $data['mission'];
        $html .= '<h3>Stammdaten</h3>';
        $html .= '<p><strong>Stichwort:</strong> ' . $escape($mission['keyword'] ?? null) . '<br>';
        $html .= '<strong>Status:</strong> ' . $escape(self::translate($mission['status'] ?? null)) . '<br>';
        $html .= '<strong>Priorität:</strong> ' . $escape(self::translate($mission['priority'] ?? null)) . '<br>';
        $html .= '<strong>Beginn:</strong> ' . $escape(UavBosApiService::toLocalTime($mission['started_at'] ?? null)) . '<br>';
        $html .= '<strong>Ende:</strong> ' . $escape(UavBosApiService::toLocalTime($mission['ended_at'] ?? null)) . '<br>';
        $html .= '<strong>Adresse:</strong> ' . $escape(implode(', ', array_filter([
            $mission['street'] ?? null,
            $mission['postal_code'] ?? null,
            $mission['city'] ?? null,
        ]))) . '<br>';
        $coordinates = isset($mission['latitude'], $mission['longitude'])
            ? $mission['latitude'] . ', ' . $mission['longitude'] : null;
        $html .= '<strong>Koordinaten:</strong> ' . $escape($coordinates) . '<br>';
        $html .= '<strong>Bemerkung:</strong> ' . $escape($mission['comment'] ?? null) . '</p>';
        if (empty($mission['ended_at']) || ($mission['status'] ?? null) === 'active') {
            $html .= '<p><em>Diese UAV-BOS-Daten sind vorläufig, da die Mission noch läuft.</em></p>';
        }

        $html .= '<h3>Eingesetzte Drohnen</h3>';
        $html .= "<table width='100%' border='1' cellpadding='5' cellspacing='0'><tr><th>Gerät</th><th>Seriennummer</th><th>Zuordnung</th><th>Flüge</th><th>Flugzeit</th><th>Max. Höhe</th></tr>";
        foreach ($data['devices'] as $stat) {
            $device = $stat['device'];
            $name = $device['name'] ?? $device['device']['name'] ?? '—';
            $flightCount = $data['flightbooks_error'] === null ? $stat['flight_count'] : null;
            $duration = $flightCount === null ? null : self::formatDuration((int) $stat['duration_minutes']);
            $height = $stat['max_height_m'] === null ? '—' : number_format((float) $stat['max_height_m'], 1, ',', '.') . ' m';
            $html .= '<tr><td>' . $escape($name) . '</td><td>' . $escape($device['serial_number'] ?? null) . '</td><td>'
                . $escape(self::translate($device['assignment_type'] ?? null)) . '</td><td>' . $escape($flightCount)
                . '</td><td>' . $escape($duration) . '</td><td>' . $escape($height) . '</td></tr>';
        }
        $html .= '</table>';

        $html .= '<h3>Flugroute</h3>';
        if (!empty($data['route_map'])) {
            $html .= '<img src="' . $escape($data['route_map']) . '" alt="UAV-BOS Flugroute" style="width: 100%; max-width: 800px; height: auto;">';
            $html .= '<p style="font-size: 9px;">Grün: Beginn, rot: Ende je Drohne. Lücken: keine Positionsdaten. Kartendaten © OpenStreetMap-Mitwirkende · <a href="https://locationiq.com">Search by LocationIQ.com</a></p>';
        } elseif (!empty($data['route_error_details'])) {
            $html .= '<p>Flugroute konnte nicht geladen werden.<br><strong>Details:</strong> '
                . $escape($data['route_error_details']) . '</p>';
        } elseif (!LocationIqStaticMapService::isConfigured()) {
            $html .= '<p>Flugroute wurde übersprungen (LocationIQ API-Key fehlt).</p>';
        } elseif (!empty($data['has_track_data']) || !empty($data['route_export_failed'])) {
            $html .= '<p>Flugroute konnte nicht geladen werden.</p>';
        } else {
            $html .= '<p>Keine UAV-BOS-Trackdaten verfügbar.</p>';
        }

        $html .= '<h3>Flugbücher</h3>';
        if (!empty($data['flightbooks_error'])) {
            return $html . '<p>Flugbücher konnten nicht geladen werden, deshalb fehlen oben auch Flüge, Flugzeit und maximale Höhe.<br><strong>Details:</strong> '
                . $escape($data['flightbooks_error']) . '</p>';
        }
        $html .= "<table width='100%' border='1' cellpadding='5' cellspacing='0'><tr><th>Gerät</th><th>Pilot</th><th>Start</th><th>Ende</th><th>Dauer</th><th>Notizen / Mängel</th></tr>";
        foreach ($data['flightbooks'] as $flightbook) {
            $notes = trim(implode(' | ', array_filter([
                $flightbook['notes'] ?? null,
                $flightbook['defect_report'] ?? null,
            ])));
            $html .= '<tr><td>' . $escape($flightbook['device']['name'] ?? null) . '</td><td>'
                . $escape($flightbook['pilot']['name'] ?? null) . '</td><td>'
                . $escape(UavBosApiService::toLocalTime($flightbook['started_at'] ?? null)) . '</td><td>'
                . $escape(UavBosApiService::toLocalTime($flightbook['ended_at'] ?? null)) . '</td><td>'
                . $escape(self::formatDuration((int) ($flightbook['duration_minutes'] ?? 0))) . '</td><td>'
                . $escape($notes) . '</td></tr>';
        }
        $html .= '<tr><th colspan="4">Flugzeit gesamt</th><th colspan="2">' . $escape(self::formatDuration((int) $data['total_duration_minutes'])) . '</th></tr>';
        $html .= '</table>';
        return $html;
    }

    /**
     * German names for the fixed values of the UAV-BOS API
     */
    private static function translate(?string $value): ?string {
        return [
            'active' => 'läuft', 'paused' => 'pausiert', 'completed' => 'abgeschlossen', 'cancelled' => 'abgebrochen',
            'low' => 'niedrig', 'normal' => 'normal', 'high' => 'hoch', 'urgent' => 'dringend',
            'own' => 'eigene', 'other_unit' => 'andere Einheit', 'guest_drone' => 'Gast-Drohne',
            'helper' => 'Helfer-App', 'external' => 'extern',
        ][(string) $value] ?? $value;
    }

    private static function formatDuration(int $minutes): string {
        return intdiv($minutes, 60) . ':' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) . ' h';
    }

    private static function sanitizeExternalError(string $message): string {
        $message = preg_replace('/([?&](?:key|api[_-]?key|token)=)[^&\s]+/i', '$1[redacted]', $message) ?? $message;
        return preg_replace('/\b(?:lic_live_|[A-Za-z0-9_-]{24,})[A-Za-z0-9_-]*\b/', '[redacted]', $message) ?? $message;
    }
}
