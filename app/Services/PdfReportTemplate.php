<?php
namespace App\Services;

/**
 * Layout of the PDF report. dompdf has no flexbox or grid, so columns are tables.
 */
class PdfReportTemplate {
    private const FONT_DIR = __DIR__ . '/../Resources/fonts';
    private const LOGO_MAX_PX = 480;

    /**
     * @param array<string, mixed> $einsatz
     * @param array<int, array<string, mixed>> $personal
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, mixed> $config
     * @param array<string, mixed>|null $uavBosData
     * @param array<string, mixed>|null $weather Without a weather station null
     */
    public static function render(array $einsatz, array $personal, array $entries, array $config, ?array $uavBosData, ?string $uavBosError, bool $useAppFont = true, ?array $weather = null): string {
        $html = '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><title>'
            . self::e('Einsatzbericht ' . $einsatz['einsatznummer']) . '</title><style>' . self::css($useAppFont) . '</style></head><body>';
        $html .= self::head($einsatz, $config);
        $html .= self::facts([
            'Einsatznummer' => $einsatz['einsatznummer'] ?? '',
            'Beginn' => self::dateTime($einsatz['startzeit'] ?? ''),
            'Ende' => self::dateTime($einsatz['endzeit'] ?? ''),
            'Dauer' => self::timeBetween($einsatz['startzeit'] ?? '', $einsatz['endzeit'] ?? ''),
            'Gruppenführer' => $einsatz['gruppenfuehrer'] ?? '',
            'Dokumentation' => $einsatz['dokumentierende'] ?? '',
            'Koordinaten' => implode(', ', array_filter([$einsatz['gps_lat'] ?? '', $einsatz['gps_lng'] ?? ''])),
        ]);
        $html .= self::people($personal);
        $html .= self::log($entries);
        if ($weather !== null) {
            $html .= self::weather($weather);
        }
        if ($uavBosData !== null || $uavBosError !== null) {
            $html .= self::uavBos($uavBosData, $uavBosError);
        }
        return $html . '</body></html>';
    }

    /**
     * Page numbers are only known after rendering, so they are not part of the HTML.
     *
     * @param array<string, mixed> $einsatz
     * @param array<string, mixed> $config
     */
    public static function addFooter(\Dompdf\Dompdf $dompdf, array $einsatz, array $config): void {
        $metrics = $dompdf->getFontMetrics();
        $font = $metrics->getFont('Barlow') ?: $metrics->getFont('DejaVu Sans');
        $canvas = $dompdf->getCanvas();
        $gray = [0.32, 0.39, 0.44];
        $y = $canvas->get_height() - 36;
        // The placeholders are wider than the numbers, so measure a typical text
        $width = $metrics->getTextWidth('Seite 10 von 10', $font, 8);
        $canvas->page_text($canvas->get_width() - 48 - $width, $y, 'Seite {PAGE_NUM} von {PAGE_COUNT}', $font, 8, $gray);

        $parts = ['Einsatzbericht ' . ($einsatz['einsatznummer'] ?? ''), 'erstellt am ' . date('d.m.Y, H:i') . ' Uhr'];
        $unit = trim((string) ($config['navigation_title'] ?? ''));
        $withUnit = implode('  ·  ', array_filter([$parts[0], $unit, $parts[1]]));
        // A long name of the unit must not run into the page number, it is also in the header
        $fits = $metrics->getTextWidth($withUnit, $font, 8) < $canvas->get_width() - 2 * 48 - $width - 12;
        $canvas->page_text(48, $y, $fits ? $withUnit : implode('  ·  ', $parts), $font, 8, $gray);
    }

    private static function css(bool $useAppFont): string {
        $fonts = '';
        foreach ($useAppFont ? ['normal' => 400, 'bold' => 600] : [] as $weight => $file) {
            $path = realpath(self::FONT_DIR . '/Barlow-' . $file . '.ttf');
            if ($path !== false) {
                $fonts .= "@font-face{font-family:Barlow;font-weight:$weight;font-style:normal;src:url('" . str_replace('\\', '/', $path) . "') format('truetype')}";
            }
        }
        return $fonts . <<<'CSS'
@page { margin: 44pt 48pt 62pt; }
body { font-family: Barlow, 'DejaVu Sans', sans-serif; font-size: 10pt; line-height: 1.35; color: #16232C; margin: 0; }
h1 { font-size: 23pt; line-height: 1.1; margin: 2pt 0 3pt; }
h2 { font-size: 13.5pt; margin: 20pt 0 6pt; page-break-after: avoid; }
h3 { font-size: 10.5pt; margin: 14pt 0 4pt; page-break-after: avoid; }
p { margin: 0 0 6pt; }
table { width: 100%; border-collapse: collapse; }
td, th { text-align: left; vertical-align: top; }
h1, p, td, .place, .keyword { overflow-wrap: anywhere; }
.muted { color: #526470; }
.kind { color: #005387; font-weight: bold; font-size: 9.5pt; }
.place, .keyword { font-size: 12pt; }
.head { border-bottom: 2pt solid #005387; }
.head td { padding-bottom: 11pt; vertical-align: middle; }
.head .logo { width: 120pt; text-align: right; }
.notice { background: #FCE9D2; color: #7A3A00; border-radius: 4pt; padding: 6pt 9pt; margin: 10pt 0 0; }
.facts { margin-top: 10pt; table-layout: fixed; }
.facts td { padding: 0 10pt 8pt 0; }
.facts .label { color: #526470; font-size: 8.5pt; }
.facts .value { font-weight: bold; }
.people td { padding: 3pt 10pt 3pt 0; border-bottom: .5pt solid #D3DADF; width: 33.3%; }
.list th { background: #E0ECF4; color: #003F66; font-size: 8.5pt; padding: 5pt 7pt; }
.list td { padding: 5pt 7pt; border-bottom: .5pt solid #D3DADF; }
.list tr { page-break-inside: avoid; }
.list .number { text-align: right; white-space: nowrap; }
.list .date { white-space: nowrap; }
.list .time { white-space: nowrap; font-weight: bold; }
.list .day td { background: #F4F6F8; font-weight: bold; font-size: 9pt; page-break-after: avoid; }
.list .total td { font-weight: bold; border-bottom: none; }
.map { width: 100%; border: .5pt solid #D3DADF; margin-top: 2pt; }
.map-box { page-break-inside: avoid; }
.legend { font-size: 8pt; color: #526470; margin-top: 3pt; }
.legend a { color: #526470; }
.dot { font-weight: bold; }
CSS;
    }

    private static function head(array $einsatz, array $config): string {
        $logo = self::logo((string) ($config['logo_path'] ?? ''));
        $art = (string) ($einsatz['einsatzart'] ?? '');
        $art = function_exists('mb_strtoupper') ? mb_strtoupper(mb_substr($art, 0, 1)) . mb_substr($art, 1) : ucfirst($art);
        $html = '<table class="head"><tr><td><div class="kind">Einsatzbericht'
            . (trim((string) ($config['navigation_title'] ?? '')) !== '' ? ' · ' . self::e($config['navigation_title']) : '') . '</div>'
            . '<h1>' . self::e($art) . '</h1><div class="place">' . self::e($einsatz['adresse'] ?? '') . '</div></td>'
            . ($logo !== null ? '<td class="logo">' . $logo . '</td>' : '') . '</tr></table>';
        if (empty($einsatz['endzeit'])) {
            $html .= '<p class="notice"><strong>Vorläufiger Bericht.</strong> Der Einsatz war beim Erstellen noch nicht abgeschlossen.</p>';
        }
        return $html;
    }

    /**
     * Label and value pairs in four columns, without empty values
     *
     * @param array<string, mixed> $facts
     */
    private static function facts(array $facts, int $columns = 4): string {
        $cells = [];
        foreach ($facts as $label => $value) {
            if (trim((string) $value) !== '') {
                $cells[] = '<td><div class="label">' . self::e($label) . '</div><div class="value">' . self::e($value) . '</div></td>';
            }
        }
        return self::rows('facts', $cells, $columns);
    }

    /**
     * @param array<int, string> $cells
     */
    private static function rows(string $class, array $cells, int $columns): string {
        $html = '';
        foreach (array_chunk($cells, $columns) as $row) {
            $html .= '<tr>' . implode('', array_pad($row, $columns, '<td></td>')) . '</tr>';
        }
        return $html === '' ? '' : '<table class="' . $class . '">' . $html . '</table>';
    }

    private static function people(array $personal): string {
        $names = array_map(static function (array $person): string {
            return trim(($person['vorname'] ?? '') . ' ' . ($person['nachname'] ?? ''));
        }, $personal);
        sort($names);
        $html = '<h2>Anwesendes Personal' . ($names ? ' <span class="muted">(' . count($names) . ')</span>' : '') . '</h2>';
        return $names === [] ? $html . '<p class="muted">Kein Personal eingetragen.</p>' : $html . self::rows('people', array_map(static function (string $name): string {
            return '<td>' . self::e($name) . '</td>';
        }, $names), 3);
    }

    private static function log(array $entries): string {
        $html = '<h2>Protokoll</h2>';
        if ($entries === []) {
            return $html . '<p class="muted">Keine Einträge.</p>';
        }
        $days = array_unique(array_map(static function (array $entry): string {
            return substr((string) $entry['zeitpunkt'], 0, 10);
        }, $entries));
        $html .= '<table class="list"><thead><tr><th style="width: 22pt" class="number">Nr.</th><th style="width: 50pt">Uhrzeit</th><th>Eintrag</th></tr></thead><tbody>';
        $lastDay = null;
        foreach ($entries as $entry) {
            $time = strtotime((string) $entry['zeitpunkt']);
            $day = substr((string) $entry['zeitpunkt'], 0, 10);
            // Dates only matter if the operation lasted past midnight
            if (count($days) > 1 && $day !== $lastDay) {
                $html .= '<tr class="day"><td colspan="3">' . date('d.m.Y', $time) . '</td></tr>';
            }
            $lastDay = $day;
            $html .= '<tr><td class="number muted">' . (int) $entry['zeilennummer'] . '</td><td class="time">' . date('H:i:s', $time)
                . '</td><td>' . nl2br(self::e($entry['text'])) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    private static function weather(array $weather): string {
        $html = '<h2>Wetter</h2>';
        if ($weather['error'] !== null) {
            return $html . self::problem('Die Wetterdaten aus UAV-BOS konnten nicht geladen werden.', $weather['error']);
        }
        $html .= '<div class="keyword">' . self::e($weather['station']) . '</div>';
        $rows = $weather['rows'];
        if ($rows === []) {
            return $html . '<p class="muted">Die Wetterstation hat während des Einsatzes keine Messwerte geliefert.</p>';
        }
        if ($weather['incomplete_from'] !== null) {
            $html .= '<p class="notice">Der Einsatz ist sehr lang. Ausgewertet sind nur die Messwerte ab ' . self::e(self::dateTime($weather['incomplete_from'])) . '.</p>';
        }
        $first = self::local($rows[0]['observed_at']);
        $last = self::local($rows[count($rows) - 1]['observed_at']);
        // Dates only matter if the operation lasted past midnight
        $timeFormat = $first->format('Ymd') === $last->format('Ymd') ? 'H:i' : 'd.m. H:i';
        $html .= self::facts([
            'Temperatur' => $weather['temperature_min'] === null ? '' : ($weather['temperature_min'] < $weather['temperature_max']
                ? self::measured($weather['temperature_min'], '') . ' bis ' : '') . self::measured($weather['temperature_max'], ' °C'),
            'Mittlerer Wind' => $weather['wind_mean'] === null ? '' : self::measured($weather['wind_mean'], ' m/s'),
            'Stärkste Böe' => empty($weather['gust']['gust_ms']) ? '' : self::measured($weather['gust']['gust_ms'], ' m/s')
                . ', ' . self::local($weather['gust']['observed_at'])->format($timeFormat) . ' Uhr',
            'Regen' => $weather['rain_max'] === null ? '' : ($weather['rain_max'] > 0 ? 'bis ' . self::measured($weather['rain_max'], ' mm/h') : 'keiner'),
        ]);
        $html .= '<table class="list"><thead><tr><th>Uhrzeit</th><th class="number">Temperatur</th><th class="number">Wind</th><th>Windrichtung</th><th class="number">Böen</th><th class="number">Regen</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $calm = $row['wind_ms'] !== null && $row['wind_ms'] < 0.1;
            $html .= '<tr><td class="time">' . self::local($row['observed_at'])->format($timeFormat) . '</td>'
                . '<td class="number">' . self::measured($row['temperature_c'], ' °C') . '</td>'
                . '<td class="number">' . self::measured($row['wind_ms'], ' m/s') . '</td>'
                . '<td>' . self::e($calm ? 'windstill' : ($row['wind_direction'] !== null ? 'aus ' . $row['wind_direction'] : '–')) . '</td>'
                . '<td class="number">' . self::measured($row['gust_ms'], ' m/s') . '</td>'
                . '<td class="number">' . self::measured($row['rain_mm_h'], ' mm/h') . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    private static function measured(?float $value, string $unit): string {
        // PHP 7 would print "-0,0"
        return $value === null ? '–' : number_format(round($value, 1) + 0.0, 1, ',', '.') . $unit;
    }

    private static function uavBos(?array $data, ?string $error): string {
        $html = '<h2>UAV-BOS-Mission</h2>';
        if ($error !== null || $data === null) {
            return $html . self::problem('Die Daten aus UAV-BOS konnten nicht geladen werden.', $error);
        }

        $mission = $data['mission'];
        if (empty($mission['ended_at']) || ($mission['status'] ?? null) === 'active') {
            $html .= '<p class="notice">Die Mission lief beim Erstellen noch, die Daten sind vorläufig.</p>';
        }
        // Keywords can be long, so they get the full width
        if (trim((string) ($mission['keyword'] ?? '')) !== '') {
            $html .= '<div class="keyword">' . self::e($mission['keyword']) . '</div>';
        }
        $html .= self::facts([
            'Status' => self::translate($mission['status'] ?? null),
            'Priorität' => self::translate($mission['priority'] ?? null),
            'Flugzeit gesamt' => $data['flightbooks'] === [] ? '' : self::duration((int) $data['total_duration_minutes']),
            'Beginn' => self::dateTime($mission['started_at'] ?? ''),
            'Ende' => self::dateTime($mission['ended_at'] ?? ''),
            'Einsatzort' => implode(', ', array_filter([
                $mission['street'] ?? '',
                trim(($mission['postal_code'] ?? '') . ' ' . ($mission['city'] ?? '')),
            ])),
            'Koordinaten' => isset($mission['latitude'], $mission['longitude'])
                ? round($mission['latitude'], 5) . ', ' . round($mission['longitude'], 5) : '',
        ]);
        if (trim((string) ($mission['comment'] ?? '')) !== '') {
            $html .= '<p><span class="muted">Bemerkung:</span> ' . nl2br(self::e($mission['comment'])) . '</p>';
        }
        return $html . self::drones($data) . self::route($data) . self::flightbooks($data);
    }

    private static function drones(array $data): string {
        $html = '<h3>Eingesetzte Drohnen</h3>';
        if ($data['devices'] === []) {
            return $html . '<p class="muted">Der Mission ist keine Drohne zugeordnet.</p>';
        }
        $html .= '<table class="list"><thead><tr><th>Drohne</th><th>Seriennummer</th><th>Zuordnung</th><th class="number">Flüge</th><th class="number">Flugzeit</th><th class="number">Max. Höhe</th></tr></thead><tbody>';
        foreach ($data['devices'] as $stat) {
            $device = $stat['device'];
            $known = $data['flightbooks_error'] === null;
            $html .= '<tr><td><strong>' . self::e(($device['name'] ?? null) ?: ($device['device']['name'] ?? null) ?: '–') . '</strong></td>'
                . '<td>' . self::e(($device['serial_number'] ?? null) ?: '–') . '</td>'
                . '<td>' . self::e(self::translate($device['assignment_type'] ?? null) ?: '–') . '</td>'
                . '<td class="number">' . ($known ? (int) $stat['flight_count'] : '–') . '</td>'
                . '<td class="number">' . ($known ? self::duration((int) $stat['duration_minutes']) : '–') . '</td>'
                . '<td class="number">' . ($stat['max_height_m'] === null ? '–' : number_format((float) $stat['max_height_m'], 1, ',', '.') . ' m') . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    private static function route(array $data): string {
        $title = '<h3>Flugroute</h3>';
        if (!empty($data['route_map'])) {
            return '<div class="map-box">' . $title . '<img class="map" src="' . self::e($data['route_map']) . '" alt="Karte mit der Flugroute">'
                . '<p class="legend"><span class="dot" style="color: #2E7D32">Grün</span>: Beginn, <span class="dot" style="color: #C62828">Rot</span>: Ende je Drohne. Lücken: keine Positionsdaten.<br>'
                . 'Kartendaten © OpenStreetMap-Mitwirkende · <a href="https://locationiq.com">Search by LocationIQ.com</a></p></div>';
        }
        if (!empty($data['route_error_details'])) {
            return $title . self::problem('Die Flugroute konnte nicht geladen werden.', $data['route_error_details']);
        }
        return $title . '<p class="muted">' . (empty($data['has_track_data'])
            ? 'Für diese Mission wurden keine Flugwege aufgezeichnet.'
            : 'Ohne LocationIQ-Key enthält der Bericht keine Karte.') . '</p>';
    }

    private static function flightbooks(array $data): string {
        $html = '<h3>Flugbücher</h3>';
        if (!empty($data['flightbooks_error'])) {
            return $html . self::problem('Die Flugbücher konnten nicht geladen werden, deshalb fehlen auch Flüge, Flugzeit und maximale Höhe.', $data['flightbooks_error']);
        }
        if ($data['flightbooks'] === []) {
            return $html . '<p class="muted">Für diese Mission gibt es keine Flugbücher.</p>';
        }
        $html .= '<table class="list"><thead><tr><th>Datum</th><th>Start</th><th>Landung</th><th class="number">Dauer</th><th>Drohne</th><th>Pilot</th><th>Notizen, Mängel</th></tr></thead><tbody>';
        foreach ($data['flightbooks'] as $flight) {
            $start = self::local($flight['started_at'] ?? null);
            $end = self::local($flight['ended_at'] ?? null);
            $nextDay = $start && $end && $start->format('Ymd') !== $end->format('Ymd');
            $html .= '<tr><td class="date">' . ($start ? $start->format('d.m.Y') : '–') . '</td><td class="time">' . ($start ? $start->format('H:i') : '–') . '</td>'
                . '<td class="time">' . ($end ? $end->format($nextDay ? 'd.m. H:i' : 'H:i') : '–') . '</td>'
                . '<td class="number">' . self::duration((int) ($flight['duration_minutes'] ?? 0)) . '</td>'
                . '<td>' . self::e(($flight['device']['name'] ?? null) ?: '–') . '</td><td>' . self::e(($flight['pilot']['name'] ?? null) ?: '–') . '</td>'
                . '<td>' . nl2br(self::e(implode("\n", array_filter([$flight['notes'] ?? null, $flight['defect_report'] ?? null])))) . '</td></tr>';
        }
        return $html . '<tr class="total"><td colspan="3">Flugzeit gesamt</td><td class="number">' . self::duration((int) $data['total_duration_minutes'])
            . '</td><td colspan="3"></td></tr></tbody></table>';
    }

    private static function problem(string $text, ?string $details): string {
        return '<p class="notice">' . self::e($text) . ($details !== null && $details !== '' ? '<br>Details: ' . self::e($details) : '') . '</p>';
    }

    /**
     * Logo as an image tag. Photos are scaled down, large ones would need too much memory in dompdf.
     */
    private static function logo(string $path): ?string {
        $path = ltrim($path, '/');
        $file = dirname(__DIR__, 2) . '/' . $path;
        if (strpos($path, 'uploads/') !== 0 || strpos($path, '..') !== false || !is_file($file)) {
            return null;
        }
        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'svg') {
            $svg = (string) file_get_contents($file);
            return '<img src="data:image/svg+xml;base64,' . base64_encode($svg) . '" alt="" style="max-width: 110pt; max-height: 58pt">';
        }
        $size = @getimagesize($file);
        // About 5 bytes per pixel are needed to decode the image
        if (!$size || !function_exists('imagecreatefromstring') || $size[0] * $size[1] > 12000000) {
            return null;
        }
        $image = @imagecreatefromstring((string) file_get_contents($file));
        if ($image === false) {
            return null;
        }
        $factor = min(1, self::LOGO_MAX_PX / max($size[0], $size[1]));
        $width = max(1, (int) round($size[0] * $factor));
        $height = max(1, (int) round($size[1] * $factor));
        // On white paper, so transparency is not needed any more
        $small = imagecreatetruecolor($width, $height);
        imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $image, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        ob_start();
        imagepng($small);
        $png = (string) ob_get_clean();
        $display = min(110 / $width, 58 / $height);
        return '<img src="data:image/png;base64,' . base64_encode($png) . '" alt="" style="width: ' . round($width * $display, 1) . 'pt; height: ' . round($height * $display, 1) . 'pt">';
    }

    /**
     * German names for the fixed values of the UAV-BOS API
     */
    private static function translate(?string $value): string {
        return [
            'active' => 'läuft', 'paused' => 'pausiert', 'completed' => 'abgeschlossen', 'cancelled' => 'abgebrochen',
            'low' => 'niedrig', 'normal' => 'normal', 'high' => 'hoch', 'urgent' => 'dringend',
            'own' => 'eigene', 'other_unit' => 'andere Einheit', 'guest_drone' => 'Gast-Drohne',
            'helper' => 'Helfer-App', 'external' => 'extern',
        ][(string) $value] ?? (string) $value;
    }

    /**
     * Local times of the app and UTC times of UAV-BOS
     */
    private static function local(?string $time): ?\DateTimeImmutable {
        if ($time === null || $time === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($time))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        } catch (\Exception $e) {
            return null;
        }
    }

    private static function dateTime(?string $time): string {
        $local = self::local($time);
        return $local ? $local->format('d.m.Y, H:i') . ' Uhr' : '';
    }

    private static function timeBetween(?string $start, ?string $end): string {
        $start = self::local($start);
        $end = self::local($end);
        return $start && $end ? self::duration(max(0, intdiv($end->getTimestamp() - $start->getTimestamp(), 60))) : '';
    }

    private static function duration(int $minutes): string {
        return $minutes < 60 ? $minutes . ' min' : sprintf('%d:%02d h', intdiv($minutes, 60), $minutes % 60);
    }

    private static function e($value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}
