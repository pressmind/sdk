# Pressmind SDK – Documentation

Welcome to the pressmind SDK documentation. This documentation covers the complete SDK — from configuration and architecture to the touristic data model, search engines, and template integration.

---

## Table of Contents

### Getting Started

| Document | Description |
|---|---|
| [Architecture & Design Patterns](architecture.md) | SDK design patterns (Registry, Active Record, Factory, Adapter, MVC, Pipeline), functional overview |
| [Configuration Reference](configuration.md) | Complete `config.json` / `pm-config.php` property reference |
| [Configuration Examples & Best Practices](config-examples.md) | Real-world configuration patterns from ~40 production installations |

### Configuration (Detail Pages)

| Document | Description |
|---|---|
| [Server & Database](config-server-database.md) | Server settings, database connection, engine configuration |
| [REST API Config](config-rest-api.md) | Client & server authentication, API keys, controller settings |
| [Logging](config-logging.md) | Log modes, storage backends, lifetime, query logging |
| [Touristic Data & Import](config-touristic-data.md) | Origins, date/state filters, offer generation, import hooks |
| [Search (MongoDB, OpenSearch, Hooks)](config-search.md) | MongoDB indexing, OpenSearch integration, search hooks |
| [Cache](config-cache.md) | Redis cache, cache types, TTL, bypass parameters |
| [Image & File Handling](config-image-file-handling.md) | Derivatives, WebP, filters, storage providers (filesystem/S3) |
| [URL Strategies](config-url-strategies.md) | Pretty URLs: channel, unique, count-up; config, field types, errors |
| [Sections, Languages & Misc](config-sections-languages-misc.md) | Sections, languages, price format, views, scaffolder |

### Data Model

| Document | Description |
|---|---|
| [MediaObject](mediaobject.md) | Central entity — properties, visibility, relations |

#### Touristic Entities

| Document | Description |
|---|---|
| [Booking Package Guide](booking-package-guide.md) | Conceptual guide — how and when Booking Packages are used, season matching, reservation date linking |
| [Booking Package](Touristic/Booking/Package.md) | Root touristic entity — duration, price_mix, IBE type |
| [Date](Touristic/Date.md) | Departure/return dates, state enum, season matching |
| [Option](Touristic/Option.md) | Services (housing, extra, ticket, sightseeing) — price_due, required groups, state enums |
| [Housing Package](Touristic/Housing/Package.md) | Accommodation groups (rooms/cabins) |
| [Transport](Touristic/Transport.md) | Outbound/return transport pairs, IATA codes, transport types |
| [Startingpoint](Touristic/Startingpoint.md) | Boarding point groups (for bus travel) |
| [Startingpoint Option](Touristic/Startingpoint/Option.md) | Individual boarding points with addresses and pricing |
| [EarlyBirdDiscountGroup](Touristic/EarlybirdDiscountGroup.md) | Early bird discount schedules |
| [EarlyBirdDiscountGroup Item](Touristic/EarlybirdDiscountGroup/Item.md) | Individual discount entries with date ranges |
| [Option Discount](Touristic/Option/Discount.md) | Age/occupancy-based discount groups |
| [Discount Scale](Touristic/Option/Discount/Scale.md) | Individual discount rules (percentage, fixed, replacement) |
| [Option Description](Touristic/Option/Description.md) | Supplementary descriptions for extras/tickets/sightseeings |
| [Insurance](Touristic/Insurance.md) | Insurance groups, insurances, alternate insurances, price tables, attributes, surcharges |

### Search & Indexing

| Document | Description |
|---|---|
| [MongoDB Search API (`pm-*` Parameters)](search-mongodb-api.md) | Complete query parameter reference for the MongoDB search |
| [MongoDB Index Configuration](search-mongodb-index-configuration.md) | How to configure the search index (descriptions, categories, touristic, groups) |
| [GPX Import and Geospatial Search](geospatial-search.md) | Webcore v2-35, GPX persistence, MongoDB radius and viewport conditions |
| [OpenSearch Configuration](search-opensearch.md) | OpenSearch fulltext search and MongoDB integration |
| [Natural Language Search](natural-language-search.md) | How natural language queries are converted into `pm-*` filters and how object type/category mappings are configured |
| [Price Selection Logic](price-selection-logic.md) | How the displayed “cheapest” price is chosen (occupancy, state, fallbacks); methods and config |

### Import & Processing

| Document | Description |
|---|---|
| [Import Process](import-process.md) | Complete import pipeline from pressmind PIM to local database |
| [Custom Import Hooks](custom-import-hooks.md) | Hook interface, feed structure, JSON examples, mapping strategies, and example implementations for external integrators |
| [Custom Import API Specification](custom-import-api-specification.md) | Standalone API contract for external CRS integrators — endpoints, response formats, field references, season matching, states |
| [Pressmind File Storage (full import)](file-storage-import.md) | `file_storage.import_enabled`, CLI (`filestorage`, `file-storage-import`), post-import downloads, orphan handling |
| [Import Safety](import-safety.md) | Orphan removal thresholds and transaction safety |
| [Schema Migration](schema-migration.md) | Automatic schema migration for new PIM fields |
| [Image Processor](image-processor.md) | Image derivatives, filters, watermarks, storage providers |
| [CheapestPrice Aggregation](cheapest-price-aggregation.md) | Price calculation pipeline, state machine, early bird discounts |
| [CheapestPriceSpeed Reference](cheapest-price-speed-reference.md) | Complete property reference for the denormalized offer price table |

### CLI Reference

| Document | Description |
|---|---|
| [CLI Reference](cli-reference.md) | Complete CLI command reference: Import (primary), Index Mongo, and all other commands with parameter documentation |
| [CLI WordPress Tools](cli-wordpress-tools.md) | WordPress helpers and WordPress-dependent CLI commands; CMS independence and when to use |
| [WordPress Full-Page Cache (PageCache)](wordpress-page-cache.md) | Redis-backed full-page cache drop-in: installation, configuration, invalidation, priming, debug headers |

### Management Backend

| Document | Description |
|---|---|
| [Management Backend](backend.md) | Web UI for config, commands, logs, data, search, docs, import and validation; standalone and WordPress entry points, auth providers, SSE streaming |

### API

| Document | Description |
|---|---|
| [Pressmind Webcore API Endpoints](pressmind-api-endpoints.md) | External PIM API endpoints used by the SDK |
| [REST API Endpoints](rest-api-endpoints.md) | SDK's own REST API with all controllers |

### Templates & Frontend

| Document | Description |
|---|---|
| [Booking Offer Table](booking-offer-table.md) | Rendering dates & prices, booking links, availability checks, CheapestPriceSpeed vs ORM loop |
| [Template Interface](template-interface.md) | PHP template system, scaffolding, `MediaObject::render()` |
| [Real-World Examples](real-world-examples.md) | 13 proven SDK usage patterns from ~80 production installations |

### Testing

| Document | Description |
|---|---|
| [Testing Guide](testing.md) | Test suites (Unit, Integration, ImportIntegration), Docker setup, API snapshot recording, coverage, writing tests |
| [Makefile Reference](makefile.md) | All Make targets for build, test runs, coverage, snapshot recording, and cleanup with usage examples |

### Troubleshooting

| Document | Description |
|---|---|
| [Troubleshooting: Missing Products](troubleshooting-missing-products.md) | 25+ diagnostic scenarios for products not appearing in search |

---

## Entity Relationship Overview

```
MediaObject
 ├── data (AbstractMediaType[])        → dynamic content fields
 ├── routes (Route[])                  → pretty URLs
 ├── brand (Brand)                     → distribution brand
 ├── agencies (Agency[])               → agency assignments
 └── booking_packages (Package[])      → touristic packages
      ├── dates (Date[])               → departure/return dates
      │    ├── transports (Transport[]) → outbound/return travel
      │    │    └── starting_points     → boarding points (bus)
      │    └── early_bird_discount_group → discounts
      ├── housing_packages (Housing\Package[])
      │    └── options (Option[])       → rooms/cabins
      │         └── discount (Discount) → age/occupancy pricing
      ├── insurance_group (Group)       → insurance offers
      │    └── insurances (Insurance[])
      │         ├── price_tables
      │         ├── attributes
      │         ├── surcharges
      │         ├── additional_insurances
      │         └── alternate_insurances
      ├── extras (Option[])             → additional services
      ├── tickets (Option[])            → entrance tickets
      └── sightseeings (Option[])       → excursions
```

---

## Data Flow Overview

```
pressmind PIM
     │
     ▼
 REST API (Webcore)
     │
     ▼
 SDK Import Pipeline
     │
     ├── MediaObject Data  → MySQL/MariaDB
     ├── Touristic Data    → MySQL/MariaDB
     ├── Images            → Image Processor → Filesystem/S3
     ├── CheapestPrice     → CheapestPriceSpeed Table (MySQL)
     └── MongoDB Index     → MongoDB (search documents)
                                │
                                ▼
                           Search Query (pm-* params)
                                │
                                ▼
                           Template Rendering
```

---

## Quick Links

- **New to the SDK?** Start with [Architecture](architecture.md) → [Configuration](configuration.md) → [Configuration Examples](config-examples.md)
- **Setting up search?** See [MongoDB Index Configuration](search-mongodb-index-configuration.md) → [Search API](search-mongodb-api.md)
- **Products not showing?** See [Troubleshooting](troubleshooting-missing-products.md)
- **Building templates?** See [Template Interface](template-interface.md) → [Real-World Examples](real-world-examples.md)
- **Rendering dates & prices?** See [Booking Offer Table](booking-offer-table.md) for the complete offer table guide
- **Understanding prices?** See [CheapestPrice Aggregation](cheapest-price-aggregation.md) and [Price Selection Logic](price-selection-logic.md)
- **CLI commands (import, index-mongo, etc.)?** See [CLI Reference](cli-reference.md); for WordPress helpers see [CLI WordPress Tools](cli-wordpress-tools.md)
- **AI/MCP discovery?** See [MCP setup](mcp-setup.md), [MCP server](mcp-server.md#ai-discovery-ai-catalogjson-mcp-server-card) and `bin/ai-catalog`
- **Full-page cache setup?** See [WordPress Full-Page Cache](wordpress-page-cache.md)
- **Web backend (config, commands, logs, validation)?** See [Management Backend](backend.md)
- **Running or writing tests?** See [Testing Guide](testing.md) → [Makefile Reference](makefile.md); for coverage metrics see [Code Coverage Summary](code-coverage-summary.md)
