# TIXORA — Spatial Data & Geospatial Features (Package A + B + C)

## 1. Scope

Implementasi ini mengikuti baseline TIXORA sampai P2. Tidak ada ketergantungan pada tabel organisasi/P3, tidak ada geofencing untuk check-in, dan tidak ada penyimpanan koordinat peserta.

Fitur yang termasuk:

- **SP-01 — Geospatial Event Location:** kolom `events.location GEOGRAPHY(POINT,4326)` nullable dan GiST index.
- **SP-02 — Interactive Event Location Map:** marker titik venue pada detail event.
- **SP-03 — Map-Based Event Exploration:** peta event publik dengan marker dan clustering sederhana.
- **SP-04 — Nearby Events:** cari event terdekat dari geolokasi browser dengan POST.
- **SP-05 — Radius-Based Event Search:** pilihan radius 1, 5, 10, 25, atau 50 km.
- **SP-06 — Event Address Geocoding & Location Picker:** pencarian alamat eksplisit (tombol, bukan autocomplete), pemilihan hasil, marker draggable, input koordinat manual, dan geolocation opsional untuk membantu Event Owner.
- **SP-07 — External Navigation:** tautan arah Google Maps dari detail event.
- **SP-08 — Marker Clustering:** pengelompokan marker berbasis grid/pixel di sisi browser.
- **SP-09 — Geospatial Event Analytics:** ringkasan coverage lokasi, distribusi kota, marker dan heatmap untuk Admin.
- **SP-10 — Spatial Clustering & Heatmap:** visual density overlay berdasarkan titik event; bukan ukuran peserta, statistik spasial inferensial, atau kernel density estimate ilmiah.

SP-11 campus area mapping dan SP-12 geofencing tidak termasuk Package A+B+C. P3 organisasi juga tidak termasuk.

## 2. Architecture

```text
PHP pages (Event Owner / User / Admin)
  ├─ Leaflet 1.9.4 + assets/spatial-maps.js
  ├─ Location picker / GeoJSON map / clustering / heat canvas
  └─ same-origin fetch
       └─ api/index.php
            └─ SpatialController
                 ├─ public event GeoJSON (GET)
                 ├─ nearby/radius search (POST)
                 └─ owner-only geocoding (POST)
                      ├─ SpatialHelper (validation + GeoJSON)
                      └─ PostgreSQL + PostGIS
                           ├─ events.location GEOGRAPHY(POINT,4326)
                           ├─ GiST partial index
                           ├─ rate_limits (existing table)
                           └─ spatial_geocode_cache
```

The existing Modular Monolith, front controller, authentication/session, PDO, and role model remain intact. The new geocoding route requires the `EVENT_OWNER` role; the read-only map and nearby endpoints return only published events.

## 3. Database migration

File: `api/migrations/020_spatial_event_locations.sql`.

Changes:

1. `CREATE EXTENSION IF NOT EXISTS postgis`.
2. Add nullable `events.location GEOGRAPHY(POINT,4326)`.
3. Add `idx_events_location_gist`, a partial GiST index for non-null locations.
4. Add `spatial_geocode_cache` with a SHA-256 query key, JSONB result, timestamps, expiry, and expiry index.

This is additive. No existing event gets coordinates inferred from `nama_tempat`/`kota`. Legacy and existing event rows can keep `location IS NULL`. No P3 table or organization relation is introduced.

### Preflight before migration

Run on a Neon testing branch (or a read-only session for inspection) before executing migration 020:

```sql
SHOW server_version;
SELECT name, default_version, installed_version
FROM pg_available_extensions
WHERE name = 'postgis';
```

After migration:

```sql
SELECT PostGIS_Full_Version();
SELECT COUNT(*) AS mapped_events FROM events WHERE location IS NOT NULL;
SELECT id, ST_Y(location::geometry) AS latitude, ST_X(location::geometry) AS longitude
FROM events WHERE location IS NOT NULL LIMIT 10;
```

The code does not enable the extension on any user database from this development environment. The migration runner applies the numbered `020` migration once and records it in `schema_migrations`. Confirm the Neon PostgreSQL major/extension availability and database-owner permission first. See [Neon extension documentation](https://neon.com/docs/extensions/pg-extensions).

### Coordinate convention

- CRS: WGS 84 / EPSG:4326.
- Point input order to `ST_MakePoint`: `(longitude, latitude)`.
- GeoJSON point coordinate order: `[longitude, latitude]`.
- `ST_DWithin` on geography accepts distances in meters.
- `location` is nullable; an event can be published and remain discoverable in the non-map event list even without a pin.

`ST_DWithin` uses meters for geography and can use available spatial indexes to narrow candidates; see [PostGIS ST_DWithin](https://postgis.net/docs/ST_DWithin.html).

## 4. Event location capture

Two Event Owner workflows expose the picker:

- New event wizard, step 1 (`pages/event-owner/buat-acara/index.php`).
- Existing event information (`pages/event-owner/edit-informasi.php`).

The Event Owner may:

1. Click the map to set a point.
2. Drag the marker to refine the position.
3. Enter latitude/longitude directly.
4. Search a venue/address using the explicit search button.
5. Optionally request the browser device location as a starting point; the owner must verify and move the marker to the actual event venue.
6. Clear both coordinates to leave the location unmapped.

The server validates paired values, numeric values, finite values, latitude range `[-90,90]`, and longitude range `[-180,180]`. The owner must already pass the existing Event Owner authentication and ownership restrictions. The location update is saved together with the existing event update.

The form's device-location control is not a venue detector. It only reads the browser's current location after permission and must not be treated as authoritative for the venue.

## 5. Geocoding provider

Forward geocoding uses an explicit server-side request to the public Nominatim Search API (`https://nominatim.openstreetmap.org/search`). The UI does not perform per-keystroke autocomplete.

Controls:

- Only authenticated `EVENT_OWNER` can call `POST /api/spatial/geocode`.
- Query length is limited to 3–180 characters.
- Authenticated Event Owner geocode endpoint is also limited to 30 requests per IP per hour; provider cache misses remain globally limited to one request per second.
- Results are limited to 5 and country filter is Indonesia (`countrycodes=id`).
- A shared database advisory lock enforces no more than one external cache-miss request per second for the application.
- Result payloads are cached for 30 days in `spatial_geocode_cache`; cache key is SHA-256 of the normalized query and country scope.
- The provider is called over HTTPS with TLS verification, timeout, and a TIXORA User-Agent.
- API provider response body, raw address query, token, and secret are not written to application logs.
- Provider errors/rate limits return a safe message; the manual map picker remains usable.

The user-facing picker explains that the submitted venue/address text is sent to OpenStreetMap Nominatim. Do not convert this explicit button into client-side autocomplete. Nominatim public usage policy: [Usage Policy](https://operations.osmfoundation.org/policies/nominatim/).

Reverse geocoding is not implemented; it was optional in the selected feature description. There is no API key for the public Nominatim service. For larger or commercial volume, select a provider with an appropriate service agreement or operate a geocoder; do not assume the public endpoint has an SLA.

## 6. Map tiles and attribution

Leaflet 1.9.4 is loaded from a pinned jsDelivr URL with Subresource Integrity. Map tile configuration is supplied using:

- `TIXORA_MAP_TILE_URL`: HTTPS URL template containing `{z}`, `{x}`, `{y}`.
- `TIXORA_MAP_ATTRIBUTION`: visible attribution text for the configured provider.

Defaults use `https://tile.openstreetmap.org/{z}/{x}/{y}.png` and visible `© OpenStreetMap contributors`. The application uses the normal browser cache and does not prefetch tile areas. Apache's `strict-origin-when-cross-origin` policy keeps the origin referrer for cross-origin map tile requests.

OSM public tile servers are best-effort and have no SLA. Their policy requires visible attribution, correct identification/referrer behavior, cache compliance, and prohibits bulk tile download/prefetch. Use a commercial/contracted tile provider or own tile hosting for sustained production traffic. See [OSM Tile Usage Policy](https://operations.osmfoundation.org/policies/tiles/).

`TIXORA_MAP_TILE_URL` is printed into the page to be used by the browser. Do not put private server credentials in this value. If the selected provider uses a browser key, use a public key restricted by referrer/domain and scope.

## 7. API contracts

### GET `/api/spatial/events`

Query parameters:

- `south`, `west`, `north`, `east`: all four viewport boundaries together (WGS84 degrees).
- `search`: optional, up to 120 characters.
- `category`: optional, up to 100 characters.

Returns GeoJSON `FeatureCollection` for only events with:

- `status_verifikasi = 'TERBIT'`;
- `deleted_at IS NULL`;
- `tanggal_selesai > NOW() - INTERVAL '1 day'` (same visibility window used by public event listing);
- `location IS NOT NULL`.

Response data is limited to 400 features per viewport. Endpoint has a per-IP request limit (120/minute). Client viewport requests do not reveal a participant location.

### POST `/api/spatial/nearby`

JSON body:

```json
{
  "latitude": -7.9666,
  "longitude": 112.6326,
  "radius_km": 5,
  "search": "seminar",
  "category": "Seminar"
}
```

- Latitude/longitude are validated server-side.
- Radius is limited to 1–50 km.
- Uses `ST_DWithin(location, origin, radius_km * 1000)` and orders by `ST_Distance`.
- Returns up to 100 public GeoJSON features including distance in meters.
- Per-IP rate limit: 30 requests/hour.
- Coordinates are sent in the POST body, are not added to the URL, and are not saved in the database or application logs.

### POST `/api/spatial/geocode`

Authenticated `EVENT_OWNER` only; CSRF is validated by the existing API router for session requests. JSON body `{ "query": "Gedung Kuliah, Malang" }`. Returns up to five candidate labels and WGS84 coordinates. Global provider miss limit: one request/second; cached results do not consume a provider request.

All endpoints use prepared PDO statements. Errors return safe API envelopes and log exception class/context without geolocation request bodies.

## 8. User and Admin screens

- Public detail (`/detail-acara?id=...`): single marker and Google Maps directions. If no coordinates exist, a non-error message explains that the organizer has not added a point.
- Public discovery (`/jelajah-acara`): viewport event markers, simple client-side clustering, radius selector, and Nearby Events results. Existing `sortBy=terdekat` continues to mean nearest event schedule (time), not geographic proximity.
- Admin (`/admin/sebaran-spasial`, dan peta pada dashboard): analitik empat indikator, filter server-side, marker clustering, legenda dinamis, ringkasan seluruh hasil filter, statistik viewport, peringkat kelompok koordinat dan distribusi kota. Filter status default seluruh tujuh status sah non-soft-deleted. Permintaan yang melebihi 2.000 acara ditolak dengan pesan mempersempit filter, bukan menampilkan total sampel.
- User (`/peta-acara`): heatmap kepadatan acara publik opsional; marker dapat ditampilkan secara independen. Batas existing tetap 400 hasil viewport dan 100 hasil radius. Indikator peserta, kuota dan kehadiran internal tidak dikirim ke browser User.
- Event Owner: tidak ditambahkan dashboard geografis baru; endpoint analitik Admin tidak dapat diakses Owner. Fitur lokasi dan editing existing tetap berlaku.

Indikator berbasis jumlah memakai intensitas logaritmik relatif terhadap viewport. Keterisian memakai titik warna tetap 0–100% dengan agregasi berbobot kapasitas untuk koordinat identik; N/A tidak digambar. Statistik historis menggunakan lokasi resmi terakhir pada `events.location`, bukan lokasi yang menunggu persetujuan atau rekonstruksi historis. Lihat [laporan final heatmap](heatmap-enhancement.md) untuk definisi, batas, API, testing, dan rollback.

## 9. Security and privacy

- Public map endpoints never return DRAF, MENUNGGU_TINJAUAN, DITOLAK, BATAL, or other unpublished event statuses. Admin analytics endpoint requires a live Admin session and may return those statuses within the authorized filtered scope.
- Only the Event Owner can geocode and edit event location; existing ownership checks are preserved.
- Input coordinates and radius are revalidated by the API/helper.
- User geolocation is requested only after a button click and browser permission; participant can also select an arbitrary origin point on the map without sharing device location. HTTPS is required by browsers for device geolocation.
- Nearby coordinates are sent as POST JSON; not saved to `users`, `events`, `tickets`, or another table.
- Geocoder query is sent to Nominatim on explicit button click; no autocomplete requests.
- `rate_limits` stores hashed IP identifiers for map/nearby requests; raw device coordinates and query text are not stored in it.
- Popups and result lists use DOM `textContent`, not raw HTML derived from event fields.
- No check-in or ticket-validity decision uses GPS. QR scanner/ticket authorization remains unchanged.

## 10. Testing

Run helper tests (no DB, no external provider):

```bash
php bin/test-spatial.php
```

Validate all PHP syntax:

```bash
find . -name '*.php' -print0 | xargs -0 -n1 php -l
```

Validate JavaScript when Node.js is installed:

```bash
node --check assets/spatial-maps.js
```

DB/PostGIS integration, API HTTP, browser rendering, Nominatim and tile access require a configured test database, PostGIS, browser, external network, and provider availability; mark them NOT RUN when these are not available.

## 11. Operational rollback

The migration is additive. Roll back application code first only if required. Do not automatically drop `events.location`, `spatial_geocode_cache`, the GiST index, or PostGIS after coordinate values exist. A schema rollback must be a separately reviewed migration with data-retention approval. Existing events, tickets, payment data, and workflows are not deleted by migration 020.


## Catatan comprehensive hardening final

Lihat [laporan Prioritas 2](priority-2-system-optimization.md) dan [environment final](environment.md). Migration terakhir 022, tanpa migration baru pada kedua prioritas. Gunakan `bin/health.php`, `bin/storage-audit.php`, `bin/maintenance-cleanup.php` untuk operasi, dan jalankan test murni `php bin/test-system-optimization.php` sebelum deploy. Aturan check-in tetap 60 menit sebelum mulai sampai sebelum selesai; pembayaran sandbox hanya opt-in nonproduction. Lokasi pengajuan tidak menjadi lokasi resmi sebelum approval. Media pada `assets/uploads` memerlukan volume persisten.
