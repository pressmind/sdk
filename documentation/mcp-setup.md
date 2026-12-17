# MCP für eine Website einrichten, prüfen und zurücksetzen

`mcp-setup` bereitet eine öffentliche, lesende MCP-Schnittstelle für eine Installation vor. Ein SDK-Update allein startet keinen Dienst. Für die Veröffentlichung braucht es ein freigegebenes Profil, einen laufenden MCP-Server und die Integration in die Website.

Der Assistent schreibt ausschließlich beim Aufruf von `--install` in ein separates Ausgabeverzeichnis. Die Anwendungskonfiguration, der Webroot, die Datenbank, die Webserver-Konfiguration und laufende Dienste bleiben unverändert. `--test` ruft die konfigurierte Website über HTTP auf.

| Ziel | Aufruf | Ergebnis |
|---|---|---|
| Voraussetzungen und Index prüfen | `--check` | Lokale Diagnose ohne Datenbank- oder HTTP-Abfrage |
| Erste Konfiguration vorbereiten | `--install --output=DIR` ohne MCP-Block | Privater, deaktivierter Vorschlag in `pm-config.mcp.php` |
| Veröffentlichung vorbereiten | `--install --output=DIR` mit aktiven Profilen | Öffentliche Dateien, Nginx-Vorlage und aktivierte Hinweise |
| Veröffentlichung nachweisen | `--test` | Vergleich der Auslieferung mit der Konfiguration und echte Tool-Aufrufe je Transport und Typ |

## 1. Laufzeit festlegen

Für den Assistenten und die Profile ist PHP ab 8.1 erforderlich. Die Beispiele verwenden die Composer-Binaries der Anwendung. In einem SDK-Checkout werden sie direkt unter `bin/` aufgerufen. Nach Aufnahme des neuen Binaries in eine SDK-Version muss Composer die Binärdateien der Anwendung bereitstellen.

```bash
export MCP_APPLICATION_PATH=/srv/catalog/app
export APP_ENV=development
export PM_CONFIG=pm-config.php
vendor/bin/mcp-setup --help
vendor/bin/mcp-setup --check
```

Der Anwendungspfad enthält die vertraute PHP-Konfiguration. Der Assistent lädt sie über denselben PHP-Adapter wie `mcp-server`. Dabei wird PHP-Code ausgeführt. Nur eigene Konfigurationsdateien verwenden. Die Beispiele setzen voraus, dass die Konfiguration `$config['development']` definiert.

| Option | Vorgabe und Bedeutung |
|---|---|
| `--application-path=DIR` | `MCP_APPLICATION_PATH`, andernfalls aktuelles Verzeichnis |
| `--pm-config=FILE` | `PM_CONFIG`, andernfalls `pm-config.php`. Nur Dateiname |
| `--env=ENV` | `APP_ENV`, andernfalls `development`. Möglich sind auch `testing` und `production` |
| `--output=DIR` | Pflicht für `--install`. Neues, privates Verzeichnis außerhalb des Webroots. Das Elternverzeichnis muss existieren |
| `--port=8080` | Lokaler Zielport der generierten Nginx-Routen, nur für `--install` |
| `--sample=place:42,offer:81` | Öffentliche Beispiel-IDs für die Detailwerkzeuge von `--test` |

**Umgebungen trennen.** Der PHP-Adapter übernimmt die obersten Schlüssel aus `development` und ersetzt sie durch gleichnamige Schlüssel der gewählten Umgebung. Ein aktiver DEV-Block kann sonst in andere Umgebungen vererbt werden. Für abweichende Umgebungen jeweils den vollständigen `mcp`-Block setzen. Bei einer isolierten Installation kann eine eigene Konfigurationsdatei die Shop-Konfiguration laden und das Profil ergänzen. Dieselbe Datei und dasselbe `APP_ENV` für Assistent und Dienst verwenden.

`--check` prüft die vom SDK in `composer.json` geforderten PHP-Erweiterungen und zusätzlich `mongodb`, die verfügbaren Klassen von `php-mcp/server` und `mongodb/mongodb`, die notwendigen Datenbankschlüssel, die MongoDB-Indexkonfiguration sowie die Profile und die Discovery-Ausgabe. Für den Dienst wird `php-mcp/server` in Version `^2.0` benötigt. Die Bibliothek ist im SDK eine optionale Abhängigkeit. Sie kann in einem eigenen Dienstprojekt installiert werden.

```bash
# Nur im dafür vorgesehenen Dienstprojekt
composer require 'php-mcp/server:^2.0'
```

Den Dienst mit Zugriff auf dasselbe SDK, die Custom-Klassen, den passenden Sprach- und Gruppenindex und die Produktdatenbank starten. Bei separaten Prozessen die Prüfung in der tatsächlichen Laufzeit des Dienstes wiederholen. Die Diagnose öffnet keine Datenbankverbindung und prüft keine Datensätze. Ein fehlendes Profil oder eine fehlende lokale Voraussetzung ergibt Exitcode 1. Bei der Ersteinrichtung ist das erwartbar. Die Dateierzeugung kann trotz fehlender lokaler Dienstbibliotheken erfolgen.

## 2. Konfiguration aus dem Index ableiten

```bash
vendor/bin/mcp-setup --install --output=/srv/catalog/private/draft-01
```

Fehlt der `mcp`-Block oder ist er ein leeres Array, entsteht nur `pm-config.mcp.php`. Alle Typen und die globale Freigabe sind deaktiviert. Ein vorhandener Legacy-Block oder ein ausdrücklich deaktiviertes Profil wird nicht überschrieben. In diesem Fall den vorhandenen Block mit der [Beispielkonfiguration](examples/pm-config.mcp.php) abgleichen.

| Quelle in der Anwendung | Verwendung im Vorschlag |
|---|---|
| `data.search_mongodb.search.build_for` | Positive Typ-IDs mit Indexdefinition erhalten einen eigenen Alias wie `type_202` |
| `data.media_types` | Zusätzliche Typen ohne Index erscheinen als übersprungen |
| `data.search_mongodb.search.categories[ID]` | Feldnamen werden je Typ als Kandidaten übernommen, auch bei einer Definition mit `null` |
| `build_for[ID][].language` und `.origin` | Ein eindeutiges Paar wird übernommen. Bei mehreren Varianten Sprache und Herkunft selbst auswählen |
| `server.webserver_http` | Vorschlag für die öffentliche Basis-URL, sofern ein einfacher HTTP- oder HTTPS-Ursprung vorliegt |

Die Erkennung wertet die Konfiguration aus. Sie kennt weder die tatsächlich importierten Inhalte noch deren fachliche Freigabe. Detailfelder bleiben leer. Die Gruppenzuordnung wird nicht aus internen IDs geraten. Bei konfigurierten Gruppen verlangt der Assistent eine öffentliche Auswahl in `mcp.search.group_keys`.

### Freigabe am Beispiel eines redaktionellen Katalogs

Die Datei aus dem Entwurf an einen privaten, verwalteten Ort kopieren und dort bearbeiten. Die folgenden IDs und Felder sind Beispiele. Für ein redaktionelles Profil genügen beispielsweise diese Angaben in der Datei.

```php
<?php
return ['mcp' => [
    'enabled' => true,
    'site_url' => 'https://catalog.example.org',
    'server_title' => 'Öffentliche Orte',
    'description' => 'Orte nach Region finden und ihre Beschreibung abrufen.',
    'representative_queries' => [
        'Welche Orte liegen in der Region Nord?',
        'Welche Beschreibung hat das Stadtmuseum?',
    ],
    'mcp_prefix' => 'mcp',
    'transport' => ['streamable_http' => true, 'sse' => true],
    'discovery' => [
        'ai_catalog' => true, 'ard' => true, 'http_headers' => true,
        'html_links' => true, 'json_ld' => true, 'robots_agentmap' => true,
        'html_page' => true, 'llms_txt' => true,
    ],
    'webmcp' => ['enabled' => false],
    'search' => ['language_code' => 'de', 'touristic_origin' => 0, 'group_keys' => ['public']],
    'default_object_type' => 202,
    'object_types' => [
        202 => [
            'enabled' => true, 'alias' => 'place',
            'tools' => ['search', 'fetch', 'get_categories'],
            'filters' => ['query'],
            'categories' => ['region' => 'area_default'],
            'fields' => [
                'title' => ['field' => 'name_default', 'type' => 'string'],
                'description' => ['field' => 'text_default', 'type' => 'text'],
            ],
        ],
    ],
]];
```

Die Konfiguration nach der Definition der Umgebungen einbinden. Für eine erste DEV-Erprobung in einer separaten Dienstkonfiguration ohne andere aktive MCP-Installationen genügt beispielsweise folgender Ausschnitt.

```php
$config['development']['mcp'] = (require '/srv/catalog/private/pm-config.mcp.php')['mcp'];
$config['testing']['mcp'] = ['enabled' => false];
$config['production']['mcp'] = ['enabled' => false];
```

Vor der Freigabe jeden Typ einzeln prüfen.

- Nur öffentlich sichtbare Gruppen, Kategorien und Werkzeuge auswählen. `search` gibt bereits Informationen aus dem Index zurück. Die Liste `fields` begrenzt die Detailausgabe von `fetch`.
- Stabile, verständliche Aliasse vergeben. Interne Kategorien aus dem Entwurf entfernen. `default_object_type` muss aktiviert sein.
- Alle aktivierten Typen müssen die gemeinsame Sprache und Herkunft im Index besitzen. Für unterschiedliche Zielgruppen oder Sprachindizes getrennte Konfigurationen verwenden.
- Optional zwei bis fünf unterschiedliche, zur Website passende Anfragen in `representative_queries` pflegen. Die Beispiele müssen mit den freigegebenen Daten und Filtern beantwortbar sein.
- Bei Angeboten die Währung, Preisbasis, Belegung und die Zulässigkeit von Anfragen mit dem Shop abgleichen. Die [vollständige Beispieldatei](examples/pm-config.mcp.php) enthält ein Angebot und einen redaktionellen Typ. Sie zeigt auch, wie der Terminfilter die Freigabe für Anfragen steuert.
- Für geschützte Inhalte braucht der Betreiber ein eigenes Zugangskonzept. Der Assistent lehnt `auth_required=true` ab. Ein Eintrag in einer Serverkarte stellt keinen Zugriffsschutz her.

## 3. Dateien für die Veröffentlichung erzeugen

```bash
vendor/bin/mcp-setup --check
vendor/bin/mcp-setup --install --output=/srv/catalog/private/release-01 --port=8080
```

Der zweite Aufruf erzeugt bei einem aktiven Profil ein Verzeichnis mit getrennten Bestandteilen. Nur aktivierte Discovery-Optionen liefern die zugehörigen Dateien.

| Datei im Release | Integration |
|---|---|
| `public/.well-known/ai-catalog.json`, `public/.well-known/ard.json` | ARD-Katalog und optionaler Alias mit `application/ai-catalog+json` |
| `public/.well-known/mcp/server-card.json` | Serverkarte mit Werkzeugen, Parametern und Transportwegen |
| `public/llms.txt`, `public/ai/index.html` | Lesbare Hinweise für Clients und Betreiber |
| `public/ai/webmcp.js` | Experimentelle Browserintegration bei aktiviertem WebMCP und Streamable HTTP |
| `nginx.conf` | Vorlage für den TLS-Serverblock mit exakten Pfaden und lokalem Proxy |
| `head.html` | Aktivierte Link-Elemente, JSON-LD und optionaler Skriptverweis für den HTML-Kopf |
| `robots.append.txt` | Nur die ergänzende `Agentmap`-Zeile für die bestehende `robots.txt` |

Ein erneuter Aufruf mit identischer Ausgabe lässt die Dateien unverändert. Beim Katalog wird der Erzeugungszeitpunkt ignoriert. Für abweichende Ausgaben ein neues Releaseverzeichnis anlegen. Der Assistent bricht bei geänderten oder zusätzlichen Dateien und symbolischen Links im Ziel ab. Er prüft keine Konflikte im späteren Webroot.

## 4. In die Website integrieren

1. Bisherige Dateien, Routen, Header, CMS-Einbindung, Dienstkonfiguration und Version für einen Rückfall sichern. Vorhandene Inhalte unter `/.well-known/`, `/ai/`, `/llms.txt` und dem MCP-Präfix abgleichen.
2. Den Server unter einem eigenen Dienstkonto an Loopback binden. Beispiel für den Vordergrundtest im Dienstprojekt mit den Variablen aus Schritt 1

   ```bash
   vendor/bin/mcp-server --application-path="$MCP_APPLICATION_PATH" \
       --transport=http --host=127.0.0.1 --port=8080
   ```

   Für dauerhaften Betrieb einen Prozessmanager verwenden. Bei Änderungen der Konfiguration den Dienst neu starten. Port und Umgebung müssen mit der vorbereiteten Version übereinstimmen.
3. Nur die freigegebenen Dateien aus `public/` unter Beibehaltung der Pfade in den Webroot übernehmen. Das versteckte Verzeichnis `.well-known` einschließen. Keine pauschale Synchronisation mit Löschung anderer Dateien verwenden. Beim Deaktivieren von Funktionen zuvor veröffentlichte Dateien und Routen gezielt entfernen.
4. `nginx.conf` prüfen und im passenden virtuellen Host einbinden. Das Beispiel setzt dessen `root` voraus. Bestehende `add_header`-Vererbung, Zugriffsschutz, TLS, Lastbegrenzung und Caches prüfen. Erst nach erfolgreichem `nginx -t` neu laden. Bei anderen Webservern die Pfade und Medientypen entsprechend übernehmen. Den Dienst über den konfigurierten Präfix unverändert erreichen lassen, einschließlich der Query-Parameter von SSE. Antworten für MCP weder puffern noch zwischenspeichern.
5. Die Ausgabe aus `head.html` einmalig in den Seitenkopf einbinden. Bei WordPress beispielsweise über `wp_head` im vorhandenen Integrationscode. Nur lokal erzeugtes, geprüftes HTML verwenden. Alternativ stehen [WebsiteDiscovery::headHtml() und linkHeader()](mcp-server.md#website-integration) zur Verfügung. Doppelte Header und Tags vermeiden.
6. Die `Agentmap`-Zeile in die vorhandene statische oder dynamische `robots.txt` integrieren. Bestehende Regeln einschließlich einer DEV-Crawlersperre beibehalten. Veraltete Verweise beim Wechsel entfernen.

Der Assistent erzeugt eine Nginx-Vorlage. Er installiert keine Pakete oder Systemdienste und führt keinen Reload aus. Beim Einsatz von Plesk oder WordPress können Fehlerseiten die Antwort auf `GET /mcp` umleiten. Bei aktiviertem Streamable HTTP liefert der Dienst für GET regulär `405` mit `Allow: POST`. Die Nginx-Vorlage reicht diese Antwort durch.

## 5. Veröffentlichung testen

```bash
vendor/bin/mcp-setup --test
# Optional eine bekannte öffentliche ID je Typ für Detailwerkzeuge verwenden
vendor/bin/mcp-setup --test --sample=place:42
```

Der Test verwendet `mcp.site_url` aus der geladenen Konfiguration. Er benötigt PHP mit `allow_url_fopen`, Netzwerkzugriff und bei HTTPS eine gültige Zertifikatskette. Er folgt keinen Weiterleitungen, sendet keine Zugangsdaten und verwendet keine vom Server gelieferten Fremd-URLs. Für ein öffentliches Deployment die endgültige HTTPS-Adresse konfigurieren.

- Der Test vergleicht die aktivierten Dateien und Medientypen mit der lokalen Ausgabe. Er prüft die aktivierte `Agentmap`, die Link-Header und die erzeugten HTML-Tags der Startseite. Änderungen durch eine HTML-Optimierung können beim exakten Vergleich auffallen.
- Für jeden aktivierten Transport prüft er `initialize`, den Servernamen, die Protokollversion und `tools/list` gegen die Serverkarte. Er ruft jedes freigegebene Werkzeug für jeden aktivierten Typ lesend auf.
- Bei `search` erwartet er einen öffentlichen Treffer. Dessen ID dient den Detailwerkzeugen, sofern keine Beispiel-ID angegeben wurde. Ein Typ mit Detailwerkzeugen ohne `search` braucht eine Beispiel-ID. Der Test vergleicht den Objekttyp, die Ergebnisstruktur, die IDs und bei demselben Objekt die URLs aus `search` und `fetch`.
- Leere Listen für optionale Leistungen oder Termine können fachlich korrekt sein. Die inhaltliche Prüfung von Preisen, Rechten und Vollständigkeit bleibt installationsabhängig. Zusätzlich eine bekannte Kategorie mit `get_categories` ermitteln, über `search` mit der Kategorie-ID ohne Volltext filtern und das Ergebnis mit dem öffentlichen Shop vergleichen. Eine gesperrte ID darf bei `fetch` keine Daten liefern.
- Der Test führt kein JavaScript aus. Bei WebMCP zusätzlich in einem unterstützten Browser die Registrierung testen. Die Veröffentlichung beweist keine automatische Nutzung durch einen bestimmten KI-Client.

**Exitcodes** sind `0` für den erfolgreichen gewählten Schritt und `1` für fehlende Voraussetzungen bei der Prüfung oder einen Fehler. Ein erfolgreiches `--install` bestätigt nur die Dateierzeugung. Bei mehr als einem Transport oder Profil ist der Test erst nach dem letzten Werkzeug erfolgreich.

## Fehlerbehebung und Rückfall

| Beobachtung | Prüfschritt |
|---|---|
| Keine Typen erkannt | Aktive Umgebung und `data.search_mongodb.search.build_for` kontrollieren |
| Unbekannte Kategorie | Feldnamen je Objekt gegen `search.categories[ID]` prüfen |
| Falsche oder fehlende Treffer | Gruppen, Sprache, Herkunft, Indexstand und bei Angeboten den Terminfilter abgleichen |
| Katalog oder Werkzeuge weichen ab | Dieselbe Releaseversion, aktive Konfiguration, Dienstneustart und zwischengespeicherte Dateien prüfen |
| HTTP 301 oder HTML statt JSON | Endgültigen Host und exakte Routen vor den CMS-Regeln prüfen |
| SSE bricht ab | Pufferung, Proxy-Timeout, Sitzungs-URL und Weiterleitung an denselben Prozess prüfen |
| Test scheitert mit HTTP 429 | Test nach Ablauf des Limits wiederholen und geeignete Grenzwerte für den Host prüfen |

Für den Rückfall zuerst die Veröffentlichung der neuen Endpunkte beenden. Vorherigen Dienst und die zugehörigen Routen, Dateien, Header, HTML-Tags und die frühere `Agentmap` gemeinsam wiederherstellen. Bei einer Erstinstallation ausschließlich die neu bereitgestellten Bestandteile entfernen. Webserver-Konfiguration prüfen, den betroffenen Dienst und Webserver kontrolliert neu laden und die vorherige Website samt Suche verifizieren. Bei einem vorhandenen Profil den Test mit dessen ursprünglicher Konfiguration wiederholen.

Weitere Details stehen in der [MCP-Referenz](mcp-server.md), insbesondere bei den [Objekttypen](mcp-server.md#optional-object-type-profiles-in-pm-configphp) und [HTTP-Transporten](mcp-server.md#profile-http-transports).
