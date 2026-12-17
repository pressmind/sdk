# Pressmind Webcore API Endpoints

This documentation describes all external Pressmind Webcore API endpoints used by the SDK.

## Overview

| Property | Value                                                |
|----------|------------------------------------------------------|
| **Base URL** | `https://webcore.pressmind.io/v2-37/rest/`           |
| **URL Format** | `{base_url}{api_key}/{controller}/{action}?{params}` |
| **Authentication** | HTTP Basic Auth with `api_user` and `api_password`   |
| **Content-Type** | `application/json; charset=utf-8`                    |
| **Encoding** | gzip                                                 |

### Example URL

```
https://webcore.pressmind.io/v2-37/rest/abc123xyz/Text/getById?ids[]=123456&withDynamicData=1&cache=0
```

## Configuration

The API credentials are configured in `config.json`:

```json
{
  "rest": {
    "client": {
      "api_key": "YOUR_API_KEY",
      "api_user": "YOUR_API_USER",
      "api_password": "YOUR_API_PASSWORD"
    }
  }
}
```

## Available Endpoints

### ObjectType/getById

Retrieves ObjectType schema definitions by ID(s).

**Used for:** Schema import and database migration

**SDK Class:** `Pressmind\Import\MediaObjectType`, `Pressmind\System\SchemaMigrator`

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/ObjectType/getById?ids[]=169&cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

---

### Text/search

Searches for Media Objects by various criteria.

**Used for:** Media Object import (full import)

**SDK Class:** `Pressmind\Import\Import`

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/Text/search?id_object_type=169&cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

**Parameters:**
- `id_object_type` - Filter by object type ID

---

### Text/getById

Retrieves detailed Media Object data by ID(s).

**Used for:** Single Media Object import

**SDK Class:** `Pressmind\Import\Import`

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/Text/getById?ids[]=123456&withDynamicData=1&cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

**Parameters:**
- `ids[]` - Array of Media Object IDs
- `withDynamicData=1` - Include the field values and all departure periods (set by the SDK importer).

Since v2-33, fields whose ObjectType is `icon` return either `null` or this payload:

```json
{
  "id": "ship",
  "name": "Ship",
  "slug": "ship",
  "url": "https://example.test/icons/ship.svg",
  "mime": "image/svg+xml",
  "style": "regular",
  "variants": [
    {
      "style": "solid",
      "url": "https://example.test/icons/ship-solid.svg",
      "mime": "image/svg+xml"
    }
  ]
}
```

The SDK stores these values through `Pressmind\ORM\Object\MediaObject\DataType\Icon`.

The technical field type is `icon` (one selected icon per field and section).
Standalone fields are exposed as a relation array, for example
`$data->symbol_default[0]->url`; the API `id` is stored as `id_icon`.
`variants` retains every style/URL/MIME entry returned by the API.

Icons inside `repeated_form` fields use the same payload. The SDK exposes these
cells with `datatype = 'icon'`, `value_string = null`, and the structured payload
in `value_icon` (including the original `id` key):

```php
$column = $data->leistungen_default[0]->rows[0]->columns[1];
$url = $column->value_icon['url'] ?? null;
$variants = $column->value_icon['variants'] ?? [];
```

An empty icon has `value_icon = null`. Icon assets remain at their API URLs;
the SDK does not download them or select a different variant. `Repeated_form::asHTML()`
renders the selected URL as an image with the icon name as alternative text,
escapes both attributes, and omits images with missing or non-HTTP(S) URLs.
Existing text, HTML, and IBE teaser cells retain their previous behavior.
Loading and deleting standalone icon and repeated-form relations is scoped to the
media data object's language; field/section separation continues to use `var_name`.
The language correction also applies to repeated forms without icon cells.

**Upgrade for repeated-form icons:**

1. Back up the database and retain the previous SDK revision.
2. Update the SDK, then run `php bin/database-integrity-check --non-interactive --static-only`
   in the bootstrapped application. This adds nullable `value_icon` (`LONGTEXT`,
   ORM type `json`) to `pmt2core_media_object_repeated_form_row_columns`.
3. Regenerate affected ObjectTypes and check their schema using the existing
   application import/integrity commands.
4. Reimport affected media objects using `mediaobject <ID> --force` in the application's
   import CLI, or run a full import. Previously
   discarded icons can only be recovered from the API. Refresh application caches
   through the normal import workflow.
5. Verify standalone icons and repeated-form icons on DEV, including replacement,
   removal, language/section separation, variants, and HTML output.

The schema extension and changed HTML output require a coordinated release.
Rollback restores the previous SDK revision and database backup together;
do not run the old SDK's schema repair against the upgraded database.

#### Webcore v2-37 upgrade

Before the first import, run the SDK database integrity check and apply the three
additive columns. Existing rows can keep null in each column.

| Table | New column | Meaning |
|---|---|---|
| `pmt2core_media_objects` | `departure_periods` | Period IDs, names, date ranges and category assignments as JSON |
| `pmt2core_media_object_dynamic_sections` | `relative_date` | Annual recurrence for a field value |
| `pmt2core_itinerary_step_text_media_objects` | `label` | Text specific to this step and linked object |

Refresh the affected objects and their itineraries after the schema update. Any
explicitly configured API endpoint must also use v2-37 to receive the new fields.
Recorded responses from earlier Webcore versions need a new snapshot for replay.

#### Reading departure-dependent fields

For an existing shop, apply the SDK database schema update (including
`pmt2core_media_object_dynamic_sections`) before running the import. Regenerate
custom media types when switching a field between an ordinary section and departure
control, especially if a static section was also named `dynamic`.
The next ordinary import refreshes objects containing seasonal or key-value data.

```php
use Pressmind\ORM\Object\MediaObject;

$hotel = new MediaObject($id, false, departureDate: '2027-01-15');
$season = $hotel->getDeparturePeriod();
$catalogs = $season['assignments'] ?? [];
$allSeasons = $hotel->departure_periods;
$content = $hotel->getDataForLanguage('de');
if ($content !== null) {
    $description = $content->beschreibung_dynamic;
    $periods = $content->getDynamicSection('beschreibung_dynamic');
    $summer = $content->getDynamicSection('beschreibung_dynamic', '2027-07-01');
    $showUpdateNotice = $summer[0]['possibly_outdated'] ?? false;
}
```

`getDynamicSection($field)` returns all periods in chronological order, including empty
field values. Supplying a departure returns a list with at most one row, with both date
boundaries inclusive. Before the first period and in a gap the list is empty. After the
last closed period the result is its row with `possibly_outdated=true`. An open end
stays valid indefinitely. Each row includes the language, both departure boundaries
and the Webcore `value`. Key-value rows also include their `columns` definitions.

For annual periods, `relative_date` is true and both boundaries use `MM-DD`.
Winter from `11-01` to `04-30` includes both November and January departures in
every year. Annual periods have no expired fallback. Only a leap year has a
departure on February 29. The year 2000 in the SDK's SQL date columns is an
internal storage detail for annual rows. Fixed dates in 2000 stay unmodified.

`getDeparturePeriod($date)` returns one period with its `assignments` and
`possibly_outdated`, or null for a gap. Without an argument it uses the object's
departure date, returning null if none is set. Each assignment retains the tree
ID, name and item list, including item IDs, codes and paths. The original
`departure_periods` property always contains the entire supplied list.

The dated property returns just the selected Webcore value. Without a departure it
returns `null`. Dates accept a calendar day in `YYYY-MM-DD` format or a
`DateTimeInterface`. To look up another departure on the same object, use
`$hotel->getDataForLanguage('de', $date)`. Each dated view keeps its own selection.
The existing positional `skipCache` boolean still works. A date may also be supplied
as the third positional argument or after `skipCache` as the fourth.

For ordinary `key_value` fields, each `DATE` column is available in the SDK row
as `datatype=date` and `value_string`. Existing source text is preserved.

`MediaObject::isSectionControlled($varName)` also identifies imported controlled
fields. For a dated object, `isPossiblyOutdated($varName, $language)` reports the
same state as the selected row. For legacy v2-35 data the SDK continues reading
the original `<var_name>_default` field and its stored `possibly_outdated` flag.

#### Picture videos / Motion Clips (since v2-35)

Picture assignments contain `image.video` if the picture media object has a video (e.g. a pressmind Motion Clip); otherwise the key is missing. `image.links` still delivers the still image, which the SDK imports as regular picture (poster).

```json
"video": {"url": "https://…/video.mp4", "mime_type": "video/mp4", "width": 1280, "height": 720, "duration": 6.04, "filesize": 4718592}
```

The SDK stores the metadata in the `video_*` columns of `pmt2core_media_object_images`. `cli/file_downloader.php` downloads the MP4 into the `file_handling` storage (`video/mp4` only). `Picture::hasVideo()` and `Picture::getVideoUri()` expose it; the URI is `null` until the download succeeded.

---

### Text/getByFilterId

Retrieves Media Objects matching a Powerfilter.

**Used for:** Powerfilter-based import

**SDK Class:** `Pressmind\Import\Powerfilter`

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/Text/getByFilterId?id_filter=42&cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

**Parameters:**
- `id_filter` - Powerfilter ID

---

### Category/all

Retrieves all category trees or specific categories by ID.

**Used for:** Category tree import

**SDK Class:** `Pressmind\Import\CategoryTree`

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/Category/all?cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

**Parameters:**
- `ids[]` - (optional) Array of category tree IDs

Since v2-33, both the tree root and every nested item may contain the same optional `icon` payload described under `Text/getById`. The SDK persists it as structured JSON on the corresponding category tree row.

---

### Itinerary/get

Retrieves itinerary data for a Media Object.

**Used for:** Itinerary/route import

**SDK Class:** `Pressmind\Import\Itinerary`

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/Itinerary/get?id_media_object=123456&cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

**Parameters:**
- `id_media_object` - Media Object ID

Webcore v2-37 adds `objects` to each `text_media_objects` grid. The SDK keeps
the order of `media_objects` and matches each label by `id_media_objects` in
that grid. Use `$step->text_media_objects[0]->label` for the first link.
This works for dateless steps and variant steps. Missing labels import as an
empty string. Escape the label as plain text in HTML templates.

Since v2-33, every itinerary port may include `coordinates` as `{ "lat": 53.5439, "lng": 9.9666 }` or `null`. The SDK normalizes the values into nullable `lat` / `lng` properties on `Itinerary\Step\Port` for both dated and dateless itineraries.

---

### StartingPoint/getById

Retrieves starting point options by ID(s).

**Used for:** Starting point/departure location import

**SDK Class:** `Pressmind\Import\StartingPointOptions`

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/StartingPoint/getById?ids[]=1&ids[]=2&cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

**Parameters:**
- `ids[]` - Array of starting point IDs

---

### EarlyBird/search

Searches for early bird discount configurations.

**Used for:** Early bird discount import

**SDK Class:** `Pressmind\Import\EarlyBird`

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/EarlyBird/search?cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

---

### Filter/search

Searches for filter definitions (Powerfilters, DataViews).

**Used for:** Powerfilter and DataView import

**SDK Class:** `Pressmind\Import\Powerfilter`, `Pressmind\Import\DataView`

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/Filter/search?cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

---

### Ports/getAll

Retrieves all port definitions (for cruise itineraries).

**Used for:** Port data import

**SDK Class:** `Pressmind\Import\Port`

Since v2-33, a port may contain `coordinates` as `{ "lat": 53.5439, "lng": 9.9666 }` or `null`. The SDK exposes the normalized values through `Port::$lat`, `Port::$lng`, and `Port::getCoordinates()`.

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/Ports/getAll?cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

---

### Brand/search

Searches for brand definitions.

**Used for:** Brand data import

**SDK Class:** `Pressmind\Import\Brand`

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/Brand/search?cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

---

### Saison/search

Searches for season definitions.

**Used for:** Season data import

**SDK Class:** `Pressmind\Import\Season`

**Example Request:**

```bash
curl -X GET \
  "https://webcore.pressmind.io/v2-37/rest/{API_KEY}/Saison/search?cache=0" \
  -H "Content-Type: application/json; charset=utf-8" \
  -u "{API_USER}:{API_PASSWORD}"
```

---

## SDK Classes Reference

| Class | Purpose |
|-------|---------|
| `Pressmind\REST\Client` | Central REST client for all API calls |
| `Pressmind\Import\Import` | Media Object import |
| `Pressmind\Import\MediaObjectType` | ObjectType schema import |
| `Pressmind\Import\CategoryTree` | Category tree import |
| `Pressmind\Import\Itinerary` | Itinerary import |
| `Pressmind\Import\StartingPointOptions` | Starting point import |
| `Pressmind\Import\EarlyBird` | Early bird discount import |
| `Pressmind\Import\Powerfilter` | Powerfilter import |
| `Pressmind\Import\DataView` | DataView import |
| `Pressmind\Import\Port` | Port data import |
| `Pressmind\Import\Brand` | Brand import |
| `Pressmind\Import\Season` | Season import |

## Error Handling

The API returns standard HTTP status codes:

- `200` - Success
- `401` - Unauthorized (invalid credentials)
- `404` - Not found
- `500` - Server error

The SDK throws exceptions for non-200 responses. Check the response body for error details.

## Notes

- All requests include `cache=0` parameter to bypass server-side caching
- The SDK uses gzip encoding for responses
- SSL verification is disabled in the SDK client (for development environments)
