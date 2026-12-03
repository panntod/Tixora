# TIXORA — Spatial Data & Geospatial Implementation Report

**Selected scope:** Package A + Package B + Package C  
**Baseline:** `Tixora-main (15).zip` uploaded by the project team  
**Architecture:** PHP Native OOP 8.2, PostgreSQL/PDO, Modular Monolith, custom front controller  
**P3:** Excluded. No organization schema or P3 dependency was introduced.

## 1. Executive summary

The selected spatial package has been implemented as a source-code delta against the uploaded repository. The solution adds optional WGS84 venue coordinates to events, a Leaflet map component, Event Owner location pickers, public event map discovery, nearby/radius search, marker clustering, Admin event distribution, and a point-density heat overlay.

The implementation retains the existing event lifecycle, account roles, event ownership checks, ticket/payment tables, and authentication model. Existing events remain valid with `events.location IS NULL`; no location was inferred from text fields and no event, ticket, payment, moderation, or account history was deleted.

The geocoding lookup is an explicit user action (not autocomplete) and uses the public Nominatim Search API with a database cache and application-wide pacing. Participant device coordinates are sent only to the radius-search endpoint through POST JSON and are not written to the database or application logs. Participants may also choose a search origin manually on the map.

No database migration, Docker build, live PostGIS setup, provider request, or production deployment was executed in this environment.

## 2. Selected features and implementation

| ID | Feature | Implementation | Status |
|---|---|---|---|
| SP-01 | Geospatial Event Location | Nullable `events.location GEOGRAPHY(POINT,4326)` plus partial GiST index | Implemented; DB migration NOT RUN |
| SP-02 | Interactive Event Location Map | Leaflet marker and venue information in the existing event location tab | Implemented; browser rendering NOT RUN |
| SP-03 | Map-Based Event Exploration | Public map uses GeoJSON viewport requests for published events | Implemented; API/browser NOT RUN |
| SP-04 | Nearby Events | Radius search from device location or manually selected map origin | Implemented; DB/API NOT RUN |
| SP-05 | Radius-Based Event Search | Radius choices 1, 5, 10, 25, 50 km; backend caps radius at 50 km | Implemented; DB/API NOT RUN |
| SP-06 | Address Geocoding & Location Picker | Click-to-set/draggable marker, coordinate fields, explicit Nominatim search | Implemented; provider NOT RUN |
| SP-07 | External Navigation | Google Maps direction link using event coordinates | Implemented; browser NOT RUN |
| SP-08 | Marker Clustering | Lightweight grid/pixel clustering in the browser | Implemented; browser NOT RUN |
| SP-09 | Geospatial Event Analytics | Admin map, event coverage counts, top-city table | Implemented; DB/browser NOT RUN |
| SP-10 | Spatial Clustering & Heatmap | Canvas density overlay for event points | Implemented; browser NOT RUN |

Not included: SP-11 campus polygon/venue catalog, SP-12 geofencing/check-in, participant tracking, and all P3 organization capabilities.

## 3. Architecture changes

- `SpatialHelper` validates coordinate pairs/ranges, creates GeoJSON FeatureCollections, and resolves map tile configuration.
- `SpatialController` serves public GeoJSON, radius search, and Event Owner-only explicit geocoding.
- The API front controller registers three spatial endpoints and applies the existing session/CSRF infrastructure to authenticated POST requests.
- Event Owner create/edit forms persist the venue point in the same event record and preserve existing owner/status restrictions.
- A shared Leaflet asset include avoids duplicating the map library and page bootstrap code.
- Public event detail and exploration pages reuse that map component.
- Admin spatial analytics is a separate Admin-only page, linked from the existing sidebar.

There is no microservice, framework, Composer dependency, or separate frontend build pipeline.

## 4. Database changes

New migration: `api/migrations/020_spatial_event_locations.sql`.

1. `CREATE EXTENSION IF NOT EXISTS postgis`.
2. Add nullable `events.location GEOGRAPHY(POINT, 4326)`.
3. Add `idx_events_location_gist` using GiST, partial where `location IS NOT NULL`.
4. Add `spatial_geocode_cache` with a SHA-256 query key, JSONB results, timestamps, expiry, and expiry index.

Coordinate convention:

- WGS 84 / SRID 4326.
- `ST_MakePoint(longitude, latitude)`.
- GeoJSON coordinates `[longitude, latitude]`.
- `ST_DWithin` on geography uses meters.

Existing rows are not backfilled. The Event Owner must place/verify the marker; a venue name or city is not geocoded automatically. The `rate_limits` table from the existing P0–P2 baseline is reused. No migration for organizations/P3 is included.

### Preflight requirement

Before applying migration 020 to a Neon branch, verify the actual PostgreSQL major version, that PostGIS is available, and that the database role can create the extension. Example read-only/preflight statements:

```sql
SHOW server_version;
SELECT name, default_version, installed_version
FROM pg_available_extensions
WHERE name = 'postgis';
SELECT has_database_privilege(current_user, current_database(), 'CREATE') AS can_create_extension;
```

If PostGIS is not listed or the role lacks permission, stop and resolve provider/version/privilege support before migration. Do not attempt the migration on production as a compatibility test.

## 5. Spatial query documentation

### Published event map

`GET /api/spatial/events`

- Accepts viewport `south`, `west`, `north`, `east` and optional search/category.
- Returns GeoJSON for `TERBIT` events only, with non-deleted rows and a non-null location.
- Preserves the public event visibility window (`tanggal_selesai > NOW() - INTERVAL '1 day'`).
- Caps a viewport response at 400 features.
- Per-IP request limit: 120 requests/minute.

### Nearby/radius search

`POST /api/spatial/nearby`

- Accepts latitude, longitude, radius, search, and category as JSON body.
- Validates WGS84 coordinate ranges and radius 1–50 km.
- Uses `ST_DWithin(location, origin, radius_km * 1000)` and orders by `ST_Distance`.
- Returns up to 100 public features with distance in meters.
- Per-IP request limit: 30 requests/hour.
- Reference coordinates are not persisted.

### Venue/address search

`POST /api/spatial/geocode`

- Requires the existing `EVENT_OWNER` role and CSRF validation.
- Accepts a single explicit query of 3–180 characters; it is not autocomplete.
- Uses Nominatim Search with an identifying User-Agent and HTTPS/TLS verification.
- Results are cached for 30 days by SHA-256 normalized query hash.
- Per-IP rate limit: 30 requests/hour; cache-miss provider calls are serialized and paced to no more than one request/second for the application.
- Provider errors are returned as safe messages; request text and raw provider response are not written to application logs.

## 6. Map provider and external services

- Leaflet 1.9.4 is pinned using jsDelivr and Subresource Integrity.
- Default development tiles use `https://tile.openstreetmap.org/{z}/{x}/{y}.png` with visible `© OpenStreetMap contributors` attribution.
- `TIXORA_MAP_TILE_URL` and `TIXORA_MAP_ATTRIBUTION` can switch the tile service without source edits.
- Public OSM standard tiles are best-effort, have no SLA, require visible attribution and valid browser Referer, must respect HTTP caching, and prohibit bulk tile prefetch/download. A contracted provider or self-hosted tiles should be selected for sustained production traffic.
- Explicit forward geocoding uses public Nominatim. Its public policy sets an absolute maximum of one request/second per application, requires application identification/attribution and caching, and forbids autocomplete. It does not provide a production SLA. For higher volume use a service with an appropriate agreement or operate a geocoder.
- Reverse geocoding was optional and is not implemented.

## 7. Security and privacy

- Existing Event Owner authentication, event ownership checks, and DRAF/DITOLAK edit restrictions remain in place.
- Public map endpoints disclose only published, eligible events.
- Input coordinate pairs and radius are validated server-side. Boolean/array coordinate values are rejected.
- PDO prepared statements are used.
- Per-IP rate-limit identifiers are SHA-256 hashes; raw IP is not inserted by the spatial controller.
- Public device location is requested only after a button click and browser permission. Manual map point selection is also available.
- Device coordinates are sent in a POST body and are not stored in `users`, `events`, `tickets`, `rate_limits`, or application logs.
- Event Owner geocoding query is sent to Nominatim only after explicit button click; the UI states that the address text goes to that provider.
- Popups, result labels, and map tooltips use DOM text nodes rather than interpolated user-controlled HTML.
- No GPS or geofence decision is used in ticket validity/check-in. Existing QR and scanner logic is untouched.
- Browser geolocation requires HTTPS/secure context and user permission.

## 8. Changed files

The list below is generated by byte comparison against the uploaded `Tixora-main (15).zip` baseline. All listed paths are included in the delta ZIP; no unchanged files are included.

| File | Status | Change |
|---|---|---|
| `.env.example` | Modified | Optional tile URL/attribution settings |
| `DEPLOY.md` | Modified | PostGIS preflight, map provider, geocoding, deploy/verification notes |
| `README.md` | Modified | Spatial feature, API, and migration overview |
| `api/controllers/OwnerController.php` | Modified | Optional coordinate persistence in existing owner API methods |
| `api/controllers/SpatialController.php` | New | GeoJSON, nearby/radius, and geocode endpoints |
| `api/helpers/EventHelper.php` | Modified | Include shared map assets in first wizard step |
| `api/helpers/SpatialHelper.php` | New | Coordinate validation, tile config, GeoJSON conversion |
| `api/index.php` | Modified | Spatial API routes/method contract |
| `api/migrations/020_spatial_event_locations.sql` | New | PostGIS location column, GiST index, geocode cache |
| `assets/spatial-maps.css` | New | Shared responsive map/picker UI styles |
| `assets/spatial-maps.js` | New | Picker, map detail/explorer, nearby search, clustering, heat overlay |
| `bin/test-spatial.php` | New | Dependency-free helper tests |
| `docs/SPATIAL_FEATURES.md` | New | Technical design and operating guide |
| `docs/SPATIAL_IMPLEMENTATION_REPORT.md` | New | This implementation report and handover |
| `index.php` | Modified | Admin spatial analytics route |
| `pages/_spatial-assets.php` | New | Shared pinned Leaflet asset include |
| `pages/admin/_sidebar.php` | Modified | Admin menu link |
| `pages/admin/sebaran-spasial.php` | New | Admin map and spatial analytics screen |
| `pages/event-owner/buat-acara/index.php` | Modified | Location picker/geocoder in create wizard and coordinate save |
| `pages/event-owner/edit-informasi.php` | Modified | Location picker/geocoder for editable event |
| `pages/event-owner/event-layout.php` | Modified | Optional inclusion of shared spatial assets |
| `pages/user/detail-acara.php` | Modified | Load coordinates, detail map, external directions |
| `pages/user/jelajah-acara.php` | Modified | Event map, nearby search, radius and manual point origin |

## 9. Testing report

| Test | Result | Evidence / limitation |
|---|---|---|
| Spatial helper tests | PASS | `php bin/test-spatial.php`: 10 passed, 0 failed |
| PHP syntax | PASS | `find . -type f -name '*.php' -print0 \| xargs -0 -n1 php -l`: 93 files passed |
| JavaScript syntax | PASS | `node --check assets/spatial-maps.js` |
| Delta comparison | PASS | Compared file bytes against uploaded ZIP baseline |
| ZIP integrity | PASS after packaging | `unzip -t` and exact archive entry verification |
| PostgreSQL integration | NOT RUN | `psql` and a configured test database are unavailable |
| PostGIS extension/migration | NOT RUN | No connection to a Neon testing branch; migration was not run |
| Spatial SQL / EXPLAIN | NOT RUN | Requires PostgreSQL/PostGIS and representative test data |
| API HTTP integration | NOT RUN | Requires a running PHP/Apache application and database |
| Browser map rendering | NOT RUN | No browser test environment available |
| OSM tile / Nominatim request | NOT RUN | No external provider request was made from this environment; local PHP cURL extension is unavailable |
| Authorization runtime | NOT RUN | Static review only; requires session/database test fixtures |
| Performance benchmark | NOT RUN | Requires test database, data volume, and browser measurements |
| Docker build | NOT RUN | Docker executable is unavailable |
| Full feature regression | NOT RUN | Requires the running application and test database |

## 10. Remaining risks and decisions

1. **Neon/PostGIS compatibility:** verify PostGIS availability/permissions for the exact target PostgreSQL major version before applying migration 020.
2. **Tile-provider operations:** default OSM tiles are for low-volume development/initial verification. Choose a contracted provider or hosted tiles before production traffic increases.
3. **Public Nominatim limits:** explicit search only, cached and paced at one request/second. The public endpoint has no SLA and can block traffic for policy violations; select a contracted service for higher demand.
4. **Existing event coverage:** old event rows remain unmapped until an Event Owner sets a point. Nearby search and the map cannot return unmapped events.
5. **Proxy IP handling:** the rate limiter uses `REMOTE_ADDR` and deliberately does not trust arbitrary `X-Forwarded-For`. Behind a shared reverse proxy, several users may share one limit. Add a documented trusted-proxy CIDR mechanism if exact client IP rate limiting is required.
6. **Response caps:** public viewport map is capped at 400 points, nearby results at 100, and Admin map sample at 1,000 points. Large datasets may need viewport pagination or clustering/aggregation on the server.
7. **Heat overlay semantics:** the heat overlay is a visual relative concentration of event points, not participant activity, a statistically calibrated kernel-density estimator, or a choropleth.
8. **No live deployment validation:** API, UI, provider, PostGIS, and Docker integration must be tested on a Neon branch and staging deployment before production.

## 11. Installation and rollback

1. Back up the repository and database; preferably create a Neon branch for test deployment.
2. Apply the delta ZIP to the repository root.
3. Verify PostGIS availability and extension permission on the test branch with the preflight SQL in `SPATIAL_FEATURES.md`.
4. Configure `TIXORA_MAP_TILE_URL` and `TIXORA_MAP_ATTRIBUTION`. Public OSM defaults are not a production SLA. Verify OSM attribution/referrer/cache policy or use a provider with a suitable agreement.
5. Ensure `TIXORA_PUBLIC_URL` is configured so Nominatim requests identify the TIXORA service in User-Agent. The user must be told that the explicit venue search sends the query to Nominatim.
6. Enable `AUTO_MIGRATE=true` only in the intended test/staging deployment after preflight, or run `php bin/migrate.php` according to the team's normal migration process. Confirm migration 020 appears in `schema_migrations` and `PostGIS_Full_Version()` returns a version.
7. Run `php bin/test-spatial.php`, the full PHP lint command, and `node --check assets/spatial-maps.js`.
8. Verify in staging: create/edit a draft event point; inspect stored lon/lat; publish using the existing workflow; open detail map; test map exploration; test manual origin and browser-location nearby; test Admin distribution/heatmap; test event ownership and role restrictions.
9. Roll back application files by restoring the previous source version if needed. Do not drop `events.location`, `spatial_geocode_cache`, the GiST index, or the extension automatically after coordinates have been saved. Any destructive schema rollback needs separate approval and a reviewed migration.

## 12. Git handover

**Branch:** `feature/spatial-data-geospatial`  
**Commit title:** `feat(spatial): add geospatial event location, discovery and analytics`

Suggested commit body:

```text
feat(spatial): add geospatial event location, discovery and analytics

Summary:
- Add optional WGS84 event venue coordinates using PostGIS.
- Add interactive maps, nearby search, radius filters, and Admin spatial analytics.

Spatial data model:
- Add nullable events.location GEOGRAPHY(POINT,4326).
- Add partial GiST index and geocode result cache.

Event location:
- Add manual/draggable location picker and explicit venue search.
- Preserve existing event workflows and owner checks.

Interactive mapping:
- Add Leaflet 1.9.4 map assets, GeoJSON viewport, clustering, and external directions.

Spatial search:
- Add nearby/radius ST_DWithin search using POST coordinates.
- Support manual map origin and optional browser geolocation.

Analytics:
- Add Admin spatial distribution, city coverage, and point-density overlay.

Security and privacy:
- Validate WGS84 coordinates and radius.
- Rate-limit endpoints; do not persist participant location.
- Restrict public map data to eligible published events.

Testing:
- PHP syntax: PASS (93 files).
- Spatial helper tests: PASS (10/10).
- JavaScript syntax: PASS.
- Database/PostGIS/browser/provider/Docker integration: NOT RUN.
```

**Pull Request title:** `Add geospatial event locations, map discovery and spatial analytics`

No remote push, branch mutation, or Git history rewrite was performed.
