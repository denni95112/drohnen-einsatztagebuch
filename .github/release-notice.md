**⚠️ Du nutzt Version 1.1.5 oder älter? Dann vor diesem Update unbedingt lesen:** Ersetze zuerst von Hand die Datei `updater/updater.php`. Der alte Updater kann Dateien löschen. Ab Version 1.1.6 kannst du direkt aktualisieren.

- **Bis 1.1.4:** Er löscht Dateien, die nicht zum Release gehören. Liegt die Datenbank im Programmordner (z. B. `einsatzbuch.db`), **wird sie beim Update gelöscht**. Auch die `.htaccess` wird gelöscht.
- **Bis 1.1.5:** Wird das Release auf dem Server nicht vollständig entpackt, löscht er Programmdateien und meldet trotzdem Erfolg. Danach ist die App nicht mehr erreichbar.

So geht es sicher:
1. Datenbank unter „Administration“ oder „Verwaltung“ herunterladen und aufbewahren.
2. Die Datei `updater/updater.php` auf dem Server durch die Datei aus diesem Release ersetzen (unten unter „Assets“ in „Source code (zip)“).
3. Erst danach das Update starten.

**App nach einem Update nicht mehr erreichbar?** „Source code (zip)“ herunterladen, entpacken und den Inhalt über die vorhandenen Dateien auf dem Server kopieren. Vorher nichts löschen. Datenbank, Konfiguration und hochgeladene Dateien sind im ZIP nicht enthalten und bleiben erhalten.

Ausführliche Anleitung: [Updates im Wiki](https://github.com/denni95112/drohnen-einsatztagebuch/wiki/Updates)
