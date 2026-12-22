**⚠️ Vor diesem Update unbedingt lesen:** Der Updater bis einschließlich Version 1.1.4 löscht Dateien, die nicht zum Release gehören. Liegt die Datenbank im Programmordner (z. B. `einsatzbuch.db`), **wird sie beim Update gelöscht**. Auch die `.htaccess` wird gelöscht, danach ist die App unter Apache nicht mehr erreichbar.

So geht es sicher:
1. Datenbank unter „Admin“ herunterladen und aufbewahren.
2. Die Datei `updater/updater.php` auf dem Server durch die Datei aus diesem Release ersetzen.
3. Erst danach das Update starten.
