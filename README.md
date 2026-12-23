# Drohnen-Einsatztagebuch

Ein webbasiertes Einsatztagebuch für Drohneneinsätze mit Dokumentation, PDF-Export und optionaler Integration mit dem Flug-Dienstbuch. Entwickelt mit PHP und SQLite, konzipiert für BOS und Drohnenbetreiber.

📖 **Ausführliche Anleitung**: [Wiki](https://github.com/denni95112/drohnen-einsatztagebuch/wiki)

---

## ✨ Funktionen

- 📋 **Einsatzverwaltung** – Einsätze erfassen, dokumentieren und abschließen
- 👥 **Personal & Drohnen** – Stammdaten verwalten, optional aus Flug-Dienstbuch
- 📝 **Live-Dokumentation** – Einträge in Echtzeit; Start, Landung, „Person gefunden“ und „Störung“ je Drohne mit einem Klick
- 📄 **PDF-Export** – Einsatzberichte als PDF
- 📱 **QR-Code & Lese-Modus** – Token-basierter Zugriff ohne Login
- 🔗 **Dashboard-Integration** – Optional Anbindung an Drohnen-Flug-und-Dienstbuch
- 🛰️ **[UAV-BOS](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/UAV-BOS)** – Optional: Mission zuordnen, Flughöhen protokollieren, Flugroute und Flugbücher im PDF
- 📍 **GPS** – Adresse per GPS ermitteln
- 🌗 **Oberfläche** – Für Handy, Tablet und PC, helle und dunkle Ansicht
- 🔐 **Authentifizierung** – Passwort + Admin-Rechte
- 🔄 **Auto-Updater** – Update-System mit Backup und Rollback

---

## 📸 Screenshots

<p>
  <a href="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/startseite.png"><img src="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/startseite.png" alt="Startseite mit laufendem Einsatz" width="400" /></a>
  <a href="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/dokumentation.png"><img src="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/dokumentation.png" alt="Laufender Einsatz mit Protokoll" width="400" /></a>
  <a href="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/neuer-einsatz.png"><img src="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/neuer-einsatz.png" alt="Neuer Einsatz" width="400" /></a>
  <a href="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/einsatzliste.png"><img src="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/einsatzliste.png" alt="Einsatzliste" width="400" /></a>
</p>

<p>
  <a href="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/handy-startseite.png"><img src="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/handy-startseite.png" alt="Startseite am Handy" width="190" /></a>
  <a href="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/handy-dokumentation.png"><img src="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/handy-dokumentation.png" alt="Laufender Einsatz am Handy" width="190" /></a>
  <a href="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/handy-lese-modus-dunkel.png"><img src="https://raw.githubusercontent.com/wiki/denni95112/drohnen-einsatztagebuch/images/handy-lese-modus-dunkel.png" alt="Lese-Modus am Handy, dunkle Ansicht" width="190" /></a>
</p>

Weitere Bilder stehen bei den jeweiligen Seiten im [Wiki](https://github.com/denni95112/drohnen-einsatztagebuch/wiki). Alle Daten sind erfunden.

---

## 🚀 Schnellstart

### Anforderungen

- PHP 7.4+
- SQLite3-Erweiterung
- PHP-Erweiterungen: PDO, PDO_SQLITE, cURL, ZipArchive, DOM/XML, GD, mbstring
- Webserver (Apache, Nginx, etc.) mit URL-Rewriting (mod_rewrite für Apache)

### Installation

1. Das [neueste Release](https://github.com/denni95112/drohnen-einsatztagebuch/releases/latest) als ZIP herunterladen und entpacken oder den Branch `release` klonen:
   ```bash
   git clone --branch release https://github.com/denni95112/drohnen-einsatztagebuch.git
   cd drohnen-einsatztagebuch
   ```

2. Webserver auf das Projektverzeichnis zeigen; PHP mit SQLite3 aktivieren; mod_rewrite (Apache) aktivieren.

3. Berechtigungen setzen (Linux/Unix):
   ```bash
   # Benutzer des Webservers, unter Debian/Ubuntu www-data
   sudo chown -R www-data:www-data .
   ```

4. Anwendung im Browser aufrufen (z.B. `http://ihre-domain/public/index.php`) – bei fehlender Konfiguration erscheint das Setup. Die [Einrichtung](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Einrichtung) durchführen (Einheit, Ort, Passwörter, Datenbankpfad, optional Dashboard-Integration). Fehlende Bibliotheken (dompdf, phpqrcode) können im Setup heruntergeladen werden.

### Update

Als Admin unter „Verwaltung“ das Update-Tool öffnen. Ablauf und manuelles Update: [Updates](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Updates).

> [!WARNING]
> **Update von Version 1.1.5 oder älter:** Vorher die Datenbank herunterladen und die Datei `updater/updater.php` auf dem Server durch die aus dem [neuen Release](https://github.com/denni95112/drohnen-einsatztagebuch/releases/latest) ersetzen. Der Updater bis 1.1.4 löscht eine Datenbank im Programmordner (z. B. `einsatzbuch.db`), der von 1.1.5 löscht Programmdateien, wenn das Release nicht vollständig entpackt wurde.

### App nach einem Update nicht mehr erreichbar?

Typisch sind die Meldung „View file not found“, eine leere Seite oder Fehler 500. Dann hat ein älterer Updater Programmdateien gelöscht. So läuft die App wieder:

1. Das Update **nicht** noch einmal starten und auf dem Server nichts löschen.
2. Beim [neuesten Release](https://github.com/denni95112/drohnen-einsatztagebuch/releases/latest) unter „Assets“ „Source code (zip)“ herunterladen und entpacken.
3. Den **Inhalt** des entpackten Ordners per FTP, SSH oder Dateimanager des Hosters in den Programmordner auf dem Server kopieren und vorhandene Dateien überschreiben. Auch die versteckte Datei `.htaccess` mitkopieren.
4. `config/`, `uploads/`, `lib/`, `backups/` und die Datenbank auf dem Server behalten. Eigene Daten sind im ZIP nicht enthalten und werden dabei nicht überschrieben.
5. App öffnen und neu anmelden.

**Fehlt die Datenbank?** Der Pfad steht in `config/config.php` unter `database_path`. Die Datei (z. B. `einsatzbuch.db`) aus der eigenen Sicherung oder dem Backup des Hosters dorthin zurückkopieren. Ist die App schon wieder erreichbar, geht das auch unter „Verwaltung“ mit „Datenbank hochladen“.

### Optionale UAV-BOS-Anbindung

Einrichten unter „Verwaltung“ → „Verbindung zu UAV-BOS“. Benötigte Rechte des API-Keys: `missions:read`, `missions:export`, `devices:read`, `telemetry:read`, `flightbooks:read`. Im laufenden Einsatz lässt sich dann eine Mission auswählen. Solange die Seite offen ist, werden die Flughöhen jede Minute abgefragt und Änderungen ab 1 m protokolliert. Mit einem LocationIQ-Key enthält das PDF zusätzlich eine Karte der Flugroute; LocationIQ erfährt dafür nur den Kartenausschnitt, nicht die Flugwege. Anleitung: [UAV-BOS](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/UAV-BOS).

---

## 📖 Verwendung & Dokumentation

Die ausführliche Bedienungsanleitung mit allen Funktionen findet sich im **[Wiki](https://github.com/denni95112/drohnen-einsatztagebuch/wiki)**:

| Thema | Wiki-Seite |
|-------|------------|
| Einstieg | [Einrichtung](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Einrichtung), [Anmeldung (Login)](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Anmeldung-Login), [Startseite](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Startseite) |
| Einsätze | [Einsatzliste](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Einsatzliste), [Neuer Einsatz](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Neuer-Einsatz), [Dokumentation](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Dokumentation) |
| Stammdaten | [Personal verwalten](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Personal-verwalten), [Drohnen verwalten](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Drohnen-verwalten) |
| Export & Teilen | [PDF-Export](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/PDF-Export), [Lese-Modus und QR-Code](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Lese-Modus-QR-Code) |
| Admin & Integration | [Admin-Login](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Admin-Login), [Verwaltung](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Verwaltung), [Dashboard-Integration](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Dashboard-Integration), [UAV-BOS](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/UAV-BOS), [Updates](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Updates) |
| Sonstiges | [Kopfzeilen-Benachrichtigungen](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Kopfzeilen-Benachrichtigungen), [Über](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Über), [Changelog](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Changelog) |

---

## 🔒 Sicherheit

- SQL-Injection-Schutz (Prepared Statements)
- CSRF-Schutz für alle Formulare und API-Endpunkte
- Passwort-Hashing (bcrypt), Session- und Token-basierte Authentifizierung
- Token-basierter Lese-Modus
- Rate Limiting für API und Anmeldung
- HTTP-Sicherheitsheader (X-Content-Type-Options, X-Frame-Options, etc.)
- Input-Validierung und XSS-Schutz
- Gesperrte Ordner und Dateien (Datenbank, Konfiguration, Logs, Backups) über `.htaccess`

**Wichtig:** Die `.htaccess` wirkt nur unter Apache mit `AllowOverride All`. Prüfen: `http://ihre-domain/einsatzbuch.db` darf keinen Download starten. Am sichersten liegt die Datenbank außerhalb des Webverzeichnisses.

Nginx (vor dem PHP-`location`-Block einfügen):

```nginx
location ~ ^/(\.git|app|backups|cache|config|includes|lib|logs|views)(/|$) { deny all; }
location ~* \.(sqlite3?|db|log|tmp)$ { deny all; }
```

IIS: Diese Ordner unter „Anforderungsfilterung“ → „Ausgeblendete Segmente“ eintragen, die Endungen unter „Dateinamenerweiterungen“ verweigern.

---

## 👨‍💻 Für Entwickler

### API-Endpunkte

| Endpunkt | Funktion |
|----------|----------|
| `POST/GET /api/v1/auth/*` | Login, Logout, Check |
| `GET/POST/PUT /api/v1/einsatz` | Einsätze auflisten, erstellen, aktualisieren |
| `GET /api/v1/einsatz/{id}/pdf` | PDF-Bericht |
| `GET/POST /api/v1/einsatz/{id}/dokumentation` | Dokumentation abrufen/hinzufügen |
| `POST /api/v1/einsatz/{id}/complete` | Einsatz abschließen |
| `GET/POST/PUT/DELETE /api/v1/personal` | Personal-Verwaltung |
| `GET/POST/PUT/DELETE /api/v1/drohnen` | Drohnen-Verwaltung |
| `POST /api/v1/flights` | Flugdaten (Dashboard-Integration) |
| `GET /api/v1/uavbos/missions` | UAV-BOS-Missionen (nur mit aktiver Verbindung) |
| `POST /api/v1/uavbos/{einsatzId}/mission` | Mission einem Einsatz zuordnen |
| `POST /api/v1/uavbos/{einsatzId}/heights` | Flughöhen abfragen und protokollieren |
| `GET /api/v1/qr?data=...` | QR-Code generieren |

Alle API-Requests erfordern Authentifizierung (außer Lese-Modus) und bei Änderungen (POST, PUT, DELETE) ein CSRF-Token. JSON-Responses: `{ "success", "data", "message" }`.

### Releases

| Branch | Wirkung eines Pushs |
|--------|---------------------|
| `staging` | Beta als GitHub-Pre-release, z. B. `1.2.3-beta.1`. Installierte Apps bieten sie nur an, wenn unter „Verwaltung“ → „Updates“ die Beta-Versionen angehakt sind. |
| `release` | Neues Release, z. B. `1.2.3`. Installierte Apps bieten es als Update an. |

Vorher `APP_VERSION` in `includes/version.php` erhöhen und die Version in `includes/changelog_data.php` eintragen. Ist die Version schon veröffentlicht, passiert nichts.

### Projektstruktur

```
├── app/          # MVC (Controllers, Models, Services, Middleware, Utils)
├── api/          # RESTful API (router, v1/)
├── views/        # Layouts, pages
├── public/       # Front Controller (index.php), css, js, vendor
├── config/       # Konfiguration
├── includes/     # version, csrf, security_headers, rate_limit, changelog_data
├── lib/          # dompdf, phpqrcode (optional, Setup-Download)
├── updater/      # Update-System
├── .htaccess     # URL-Rewriting
├── index.php     # Weiterleitung zu public/
└── bootstrap.php
```

---

## ℹ️ Weitere Informationen

- **Verwandtes Projekt**: [Drohnen-Flug-und-Dienstbuch](https://github.com/denni95112/drohnen-flug-und-dienstbuch)
- **Lizenz**: MIT – siehe [LICENSE](LICENSE)
- **Autor**: [Dennis Bögner](https://github.com/denni95112) (@denni95112)
