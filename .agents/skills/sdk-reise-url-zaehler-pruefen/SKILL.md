---
name: sdk-reise-url-zaehler-pruefen
description: Klärt wechselnde numerische Suffixe wie -001 an Reise-URLs aus dem pressmind-SDK-Import. Unterscheidet gleichnamige Objekte und überlappende Importe derselben ID. Bei reinen WordPress-Weiterleitungen ohne SDK-Routenwechsel greift der Ablauf nicht.
---

# Wechselnde Reise-URL prüfen

Im Brain gezielt nach „travelshop URL-Slug Counter -001“ und „TS-URL-COUNTUP-01“ suchen. Als Einstieg genügen Objekt-ID, betroffene Domain und die beiden Pfade.

1. Basis- und nummerierte URL lesend vergleichen. HTTP-Status, Canonical und die im HTML ausgegebene Objekt-ID festhalten. Ein 410 belegt nur, wie der Shop auf diesen Aufruf antwortet. Auch ein GET auf `pm-import.php` oder die Importvorschau kann Daten verändern.
2. In der wirksamen Umgebung für den Objekttyp `media_types_pretty_url`, Strategie, Sprache und namensbildende Felder feststellen. Bei `count-up` in `pmt2core_routes` die exakten Kandidaten und alle Routen der betroffenen ID mit ihren Eigentümern vergleichen. Bei zwei IDs Namen, Pools und Channel-Zuweisungen prüfen. Ein fachlich passender nummerierter Link kann korrekt sein.
3. Wechselt eine einzelne ID zwischen zwei Pfaden, die Zugriffsprotokolle **aller Domains mit derselben Importdatenbank** nach Importaufrufen für diese ID durchsuchen. Zeitstempel auf dieselbe Zeitzone bringen und mit den Detailseitenaufrufen vergleichen. Zeitnahe Aufrufe belegen keine bestimmte SQL-Reihenfolge.
4. Bei Verdacht auf einen Doppelimport zwei SDK-Importe mit getrennten InnoDB-Verbindungen in einer isolierten Testdatenbank überlappen lassen. Den ersten Import nach dem ersten konsistenten Lesen offenhalten, dann den zweiten starten. Bei Prüfung der Sperre das tatsächliche Warten auf die Hash-Zeile derselben ID nachweisen. Der Test benötigt einen Import mit Routenneubildung, ein unveränderter Import-Hash kann diese überspringen.
5. Die gespeicherten Zuordnungen nach beiden erfolgreichen Importen auslesen. Eine alleinige Reise behält die Basis-URL. Eine zweite gleichnamige Reise behält ihren eigenen Suffix. Auch eine bereits nummerierte Reise darf beim erneuten Berechnen nicht von `-001` auf `-002` springen. Die Beispiele im SDK laufen mit `vendor/bin/phpunit tests/Unit/ORM/Object/MediaObjectPrettyUrlTest.php`.

Herkunft im Brain: „Session 2026-12-02 Gruber Golfreisen URL-Wechsel -001 bei Doppelimport AMIS 470972“.
