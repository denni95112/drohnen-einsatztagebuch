<?php
/**
 * Changelog data
 * This file contains all version history and changelog entries
 */

$changelog = [
    [
        'version' => '1.1.8',
        'date' => '2026-12-23',
        'changes' => [
            'Neuer Einsatz: „Auch als Standort im Flug- und Dienstbuch anlegen“ ist jetzt vorausgewählt. Ohne Koordinaten startet der Einsatz trotzdem, dann ohne Standort',
            'UAV-BOS: Für Wetterdaten braucht der API-Key zusätzlich das Recht weather:read (optional)',
            'Lese-Modus: Link und QR-Code gelten nur noch, bis der Einsatz abgeschlossen ist. Danach ist das Protokoll nur mit Anmeldung lesbar',
        ],
        'bugfixes' => [
            'UAV-BOS: Flughöhen im Protokoll, im PDF und in der Live-Lage waren rund 43 m zu hoch (Höhe über dem Ellipsoid). Jetzt ist es die Höhe über dem Startpunkt. Bereits gespeicherte Einträge ändern sich nicht',
            'Kurz nach einem Update konnten gleichzeitige Aufrufe einen Datenbankfehler zeigen',
        ],
        'new_features' => [
            'Laufender Einsatz: Art und Ort lassen sich korrigieren, jede Änderung steht im Protokoll',
            'Neuer Einsatz: Eine eingetippte Adresse setzt auch die Koordinaten, statt den Standort des Geräts zu behalten',
            'Neuer Einsatz: Koordinaten werden in eine kurze Adresse umgewandelt (Straße, Ort)',
            'Beta-Updates: in der Verwaltung wählbar, ob auch Beta-Versionen als Update angeboten werden (Standard aus)',
            'Einsatz abschließen beendet auch die verknüpfte UAV-BOS-Mission. Der API-Key braucht dafür das Recht missions:write',
            'Startseite zeigt laufende UAV-BOS-Missionen ohne Einsatz, „Einsatz aus Mission starten“ füllt das Formular aus',
            'Neuer Einsatz: laufende UAV-BOS-Mission antippen, Art, Ort, Koordinaten und Einsatznummer werden übernommen',
            'Live-Lage im Einsatz: Karte mit Drohnen, Höhe, Akku und Restflugzeit, einklappbar; auf breiten Monitoren als eigene, einklappbare Spalte',
            'Lagemonitor: eigene Vollbildseite für Fernseher, Einsatzleitwagen oder Handy, mit eigenem Link und QR-Code teilbar. Karte, Protokoll und einzelne Streams sind pro Einsatz wählbar, mit dem Abschluss des Einsatzes ist er gesperrt',
            'Livestreams: Freigabe-Links (z. B. aus UAV-BOS) fest in der Verwaltung oder pro Einsatz hinterlegen, Anzeige im Einsatz und im Lagemonitor',
            'Schnittstelle für das Programm „Drohnen Flugzeit Kalkulation“: Hinweise zur Umkehr im laufenden Einsatz und auf dem Lagemonitor. Einrichten unter „Verwaltung“ mit einem eigenen Token',
            'Wetterstation einbeziehen (pro Einsatz wählbar): Wetter im Protokoll beim Einschalten und bei jedem Start, Übersicht im PDF',
        ]
    ],
    [
        'version' => '1.1.7',
        'date' => '2026-12-23',
        'changes' => [
            'Verwaltung: Punkte im Feld zeigen, dass ein Token oder Key gespeichert ist',
            'UAV-BOS: „Verbindung testen“ prüft alle nötigen Rechte des API-Keys und nennt fehlende',
            'UAV-BOS: Flugwege werden nicht mehr an LocationIQ übertragen, nur noch der Kartenausschnitt',
            'UAV-BOS: Status, Priorität und Zuordnung stehen im PDF auf Deutsch',
        ],
        'bugfixes' => [
            'UAV-BOS: Die Karte im PDF zeigte bei mehreren Drohnen nur einen Teil der Flugwege',
            'UAV-BOS: Die Flugroute enthielt auch die Wege von Helfern, Fahrzeugen und Fernsteuerungen',
            'UAV-BOS: Bei Missionen mit mehr als 100 Geräten konnten Drohnen fehlen, Gast-Drohnen fehlten im PDF immer',
            'UAV-BOS: Fehlende Rechte für die Flughöhen wurden nicht gemeldet',
            'UAV-BOS: Ohne Zugriff auf die Flugbücher fehlten im PDF alle Missionsdaten',
        ],
        'new_features' => [
            'Einsatzbericht (PDF) neu gestaltet: Logo, Einsatzdauer, deutsche Datumsangaben, übersichtliche Tabellen und Seitenzahlen; laufende Einsätze sind als vorläufig gekennzeichnet',
        ]
    ],
    [
        'version' => '1.1.6',
        'date' => '2026-12-23',
        'changes' => [
            'Neues Design und alle weiteren Neuerungen: siehe Version 1.1.5',
        ],
        'bugfixes' => [
            'Updater löschte Programmdateien und meldete trotzdem Erfolg, wenn das Release auf dem Server nicht vollständig entpackt wurde. Jetzt bricht er vorher ab und ändert nichts',
            'Updater bricht ab, wenn das Backup unvollständig ist, statt es am Ende zurückzukopieren',
        ],
        'new_features' => [
        ]
    ],
    [
        'version' => '1.1.5',
        'date' => '2026-12-23',
        'changes' => [
            'Nach dem Update ist eine erneute Anmeldung nötig. Früher geteilte Lese-Links und QR-Codes sind ungültig',
            'Abgeschlossene Einsätze können nicht mehr geändert werden (außer der Einsatznummer)',
            'Schutz vor Passwort-Raten: Sperre für 15 Minuten nach 5 Fehlversuchen',
        ],
        'bugfixes' => [
            'Updater löschte die Datenbank, wenn sie im Programmordner lag, die .htaccess und das eigene Backup',
            'Einsatzprotokolle waren ohne Anmeldung abrufbar; jeder Lese-Link öffnet jetzt nur noch seinen Einsatz',
            'Das Passwort stand lesbar im Cookie',
            'Datenbank, Konfiguration und Logs sind unter Apache nicht mehr direkt abrufbar',
            'Schutz vor gefälschten Anfragen fremder Webseiten (CSRF)',
            'Protokollzeiten in deutscher Ortszeit statt UTC, falls der Server keine Zeitzone vorgibt',
            'Meldung, wenn ein Flug nicht ins Flug-Dienstbuch eingetragen werden konnte',
            'Anführungszeichen im Protokoll und im Namen der Einheit',
            'Lange Wartezeiten ohne Internetverbindung',
            'Fehler 500 bei der Anmeldung, wenn vorher ein Entwicklungsstand installiert war',
        ],
        'new_features' => [
            'UAV-BOS-Anbindung (optional): Mission einem Einsatz zuordnen, Flughöhen automatisch protokollieren, Drohnen, Flugbücher und Flugroute im PDF',
            'Neues Design für beide Apps: gleiche Navigation, helle und dunkle Ansicht, große Schaltflächen, gut am Handy bedienbar',
        ]
    ],
    [
        'version' => '1.1.4',
        'date' => '2026-05-29',
        'changes' => [
            'Dokumentation: Quick Actions, Einsatz-Nr. und Personal in einem Akkordeon; Quick Actions standardmäßig geöffnet',
            'Dokumentation: Einsatznummer auch nach Abschluss des Einsatzes bearbeitbar (Tab „Einsatz-Nr.“)',
            'Dokumentation: Quick-Action-Karten für Drohnen nebeneinander mit horizontalem Scrollen',
            'Personal-Auswahl (Dokumentation und Neuer Einsatz): zweispaltige Checkbox-Liste mit kompakterem Abstand',
            'Flug-Dienstbuch-API: deaktivierte Piloten werden nicht mehr in Auswahllisten angezeigt (Personal-Tab, Neuer Einsatz, Quick Actions)',
        ],
        'bugfixes' => [
            'Dokumentation: Tab „Personal“ fehlte bei aktivierter Dashboard-API – wieder verfügbar',
            'Dokumentation: Anwesendes Personal wurde bei API-Betrieb aus der lokalen Datenbank statt aus aktiven Flug-Dienstbuch-Piloten geladen',
        ],
        'new_features' => [
        ]
    ],
    [
        'version' => '1.1.3',
        'date' => '2026-04-01',
        'changes' => [
            'Statische Assets (CSS, JS, Leaflet, Logo): URL-Pfad wird aus dem Skript-Pfad ermittelt (`getPublicAssetUrlPath`) – funktioniert auch, wenn die Anwendung in einem Unterverzeichnis liegt (nicht mehr fester Pfad `/public/…` von der Domainwurzel)',
            '`.gitignore`: nur noch `/vendor/` im Projektroot (Composer); `public/vendor/leaflet/` wird versioniert und beim Deploy mit ausgeliefert (behebt 404 für Leaflet auf dem Server)',
        ],
        'bugfixes' => [
        ],
        'new_features' => [
        ]
    ],
    [
        'version' => '1.1.2',
        'date' => '2026-03-31',
        'changes' => [
            'Flug-Dienstbuch-API: Flugstandorte werden nur noch aus den letzten 7 Tagen geladen (passend zum Flug-Dienstbuch)',
            'HTTP-Zugriff auf die Dashboard-API über PHP-Streams, falls cURL nicht installiert ist (z. B. „Verbindung testen“ und alle API-Aufrufe)',
            'Content-Security-Policy: Leaflet (Karte) lokal ausgeliefert; Nominatim für Geocoding in connect-src erlaubt',
        ],
        'bugfixes' => [
            'Admin: „Verbindung testen“ führt nicht mehr zu HTTP 500, wenn die Datenbank nicht erreichbar ist (Test läuft vor DB-Verbindung)',
            'Admin: API-Test funktioniert ohne php-curl, sofern allow_url_fopen aktiv ist',
        ],
        'new_features' => [
            'Bei aktivierter Dashboard-API: Personal wird bei jedem Start eines neuen Einsatzes (Formular und REST-API) mit dem Flug-Dienstbuch abgeglichen',
            'Neuer Einsatz: optional „Als Flugstandort im Flug-Dienstbuch anlegen“ (Koordinaten + Adresse per API)',
            'Neuer Einsatz: Karte im Dialog (Leaflet), Ortssuche per Adresse/Stadt (Nominatim), Alternative wenn GPS ausfällt',
        ]
    ],
    [
        'version' => '1.1.1',
        'date' => '2026-02-11',
        'changes' => [
        ],
        'bugfixes' => [
            'Piloten mit ungültigen Lizenzen können nicht mehr als Drohnenpilot ausgewählt werden. (Co-Pilot weiterhin möglich)',
        ],
        'new_features' => [
        ]
    ],
    [
        'version' => '1.1.0',
        'date' => '2026-02-08',
        'changes' => [
            'Vollständige Code-Umstrukturierung mit MVC-Pattern',
            'RESTful API-Architektur implementiert',
            'Neue organisierte Ordnerstruktur (app/, api/, views/, public/)',
            'Alle Backward-Compatibility-Wrapper entfernt',
            'Front-Controller-Pattern für Web-Seiten',
            'PSR-4 Autoloader für Klassen',
            'Moderne API-Endpunkte unter /api/v1/',
            'Alle JavaScript-Dateien auf RESTful API umgestellt',
            'Alle Views auf neue Struktur aktualisiert',
            'Klarere Trennung von Controller, Model und View',
            'Middleware-System für Authentifizierung, CSRF-Schutz und Rate Limiting',
            'Service-Layer für Business-Logik',
            'Verbesserte Code-Organisation und Wartbarkeit'
        ],
        'bugfixes' => [

        ],
        'new_features' => [
            'Drohnen Mission Mapper-Beta jetzt verfügbar',
            'RESTful API für alle Funktionen',
            'Moderne MVC-Architektur',
            'Service-Layer für Business-Logik',
            'Dashboard-Integration über APIhinzugefügt',      
            'Middleware-System für Sicherheit',
            'PSR-4 Autoloading',
            'Front-Controller für Web-Seiten',
            'Organisierte Projektstruktur',
            'Verbesserte API-Dokumentation',
            'Wiki Link hinzugefügt'
        ]
    ],
    [
        'version' => '1.0.1',
        'date' => '2026-01-11',
        'changes' => [
        ],
        'bugfixes' => [
            // List of bugfixes
        ],
        'new_features' => [
            'Buy Me a Coffee Button hinzugefügt',
            'Update-Tool für direkte Aktualisierung von GitHub Releases',
            'Changelog-Seite hinzugefügt',
            'Update-Tool Integration hinzugefügt',
            'Fehlende Bibliotheken werden in Admin-Bereich neu installieren'
        ]
    ],
    [
        'version' => '1.0.0',
        'date' => '2025-11-29',
        'changes' => [
            'Erste stabile Version'
        ],
        'bugfixes' => [
            // No bugfixes in initial version
        ],
        'new_features' => [
            'Flugprotokoll-Verwaltung',
            'Pilot-Verwaltung',
            'Batterie-Verfolgung',
            'Standort-Verwaltung',
            'Dashboard mit Flugstatistiken',
            'Sichere Authentifizierung',
            'PWA-Unterstützung',
            'Admin-Funktionalität'
        ]
    ]
];
