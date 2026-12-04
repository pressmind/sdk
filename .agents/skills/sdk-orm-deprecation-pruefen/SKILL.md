---
name: sdk-orm-deprecation-pruefen
description: Diagnostiziert HTTP 500 mit PHP-Deprecation aus dem pressmind-SDK und prüft, ob ein SDK-Update, eine ORM-Korrektur oder der Fehlerhandler des aufrufenden Shops hilft. Für Deprecations im SDK-Aufrufpfad, nicht für allgemeine API-Ausfälle oder Release-Deployments.
---

# SDK-Deprecation im Shop eingrenzen

Ausgangspunkt sind Fehlermeldung, betroffener Endpunkt und ein konkretes Beispiel. Im Brain zuerst Ticketnummer und Methode suchen, bei der Preisabfrage auch `TS-SDK-DEP-01` und `TS-SDK-PREIS-01`.

1. Je betroffener Umgebung den installierten SDK-Hash aus `vendor/composer/installed.json` mit `composer.lock` vergleichen. Die tatsächlich geladenen Dateien und den Fehlerpfad gegen den vorgesehenen Zielcommit prüfen. Gleicher Code am Fehlerort schließt ein Update als Abhilfe erst aus, wenn auch der Aufrufpfad und die auslösende Bedingung gleich sind.
2. Vom Endpunkt bis zur Meldung verfolgen. Bei `@trigger_error` prüfen, ob der registrierte PHP-Handler unterdrückte Fehler über `error_reporting() & $errno` erkennt und wie er Deprecations behandelt. Mit demselben Aufruf einen Regressionstest schreiben, der `E_USER_DEPRECATED` in eine Exception umwandelt und den vorigen Handler in `finally` wiederherstellt. Vor dem Fix muss er mit der gemeldeten Meldung scheitern.
3. Bei einem SDK-Fix die interne Abfrage korrigieren. Bei komplexen Filtern Werte binden und Gruppierung, Sortierung, Limit, Ergebnisobjekte und Query-Cache beibehalten. Die Deprecation für Aufrufer der veralteten öffentlichen Syntax erhalten. Für `getCheapestPrices()` auch Belegung, Status-Fallback, Nullpreis-Konfiguration und Aufrufer aus den Buchungspaketen prüfen. SQL-Mocks auf Platzhalter **und** gebundene Werte prüfen.
4. Vom SDK-Wurzelordner zuerst den Regressionstest, dann `vendor/bin/phpunit --no-coverage --do-not-cache-result tests/Unit/ORM` ausführen. Ein grüner SDK-Test belegt den lokalen Fix. Für einen beauftragten Shop-Hotfix separat auf der Zielumgebung denselben Detailaufruf prüfen. HTTP-Status, fachliches Erfolgsfeld und angefragte Produkt-ID festhalten. Liegt nur ein Access-Log vor, deckt es lediglich den Status ab.

Herkunft im Pressmind Brain: „Session 2026-11-19 CroisiEurope Sales-API HTTP 500 und SDK-Preisabfrage AMIS 466893“.
