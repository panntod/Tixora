<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../helpers/ApiResponse.php';
require_once __DIR__ . '/../helpers/SpatialHelper.php';
require_once __DIR__ . '/../helpers/AppLogger.php';
require_once __DIR__ . '/../helpers/AuthHelper.php';

/** Public, read-only geospatial endpoints for published TIXORA events. */
final class SpatialController
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getInstance()->getConnection();
    }

    /** GET /api/spatial/admin-analytics — complete filtered dataset, never participant identities. */
    public static function getAdminAnalytics(): void
    {
        header('Cache-Control: private, no-store');
        if (!AuthHelper::isSessionUserActive()) ApiResponse::error('Silakan login kembali.', 'UNAUTHENTICATED', null, 401);
        if (($_SESSION['user']['role']??null)!==AuthHelper::ROLE_ADMIN) ApiResponse::error('Akses khusus Admin.', 'FORBIDDEN', null, 403);
        require_once __DIR__.'/../helpers/SpatialAnalyticsHelper.php';
        if (!SpatialAnalyticsHelper::allowRequest($_SESSION,time())) {
            session_write_close();header('Retry-After: 60');
            ApiResponse::error('Terlalu banyak permintaan analitik. Coba lagi dalam satu menit.','RATE_LIMITED',null,429);
        }
        session_write_close();
        try { $filters=SpatialAnalyticsHelper::filters($_GET); }
        catch(InvalidArgumentException $e) { ApiResponse::error($e->getMessage(),'INVALID_FILTER',null,422); }
        try { ApiResponse::success('Analitik geografis berhasil dimuat.',SpatialAnalyticsHelper::load(Database::getInstance()->getConnection(),$filters)); }
        catch(LengthException $e) { ApiResponse::error($e->getMessage(),'FILTER_TOO_BROAD',['limit'=>SpatialAnalyticsHelper::LIMIT],422); }
        catch(Throwable $e) { AppLogger::error(__CLASS__,__FUNCTION__,$e); ApiResponse::error('Analitik belum dapat dimuat. Coba lagi atau hubungi administrator.','ANALYTICS_UNAVAILABLE',null,503); }
    }

    /** GET /api/spatial/events — GeoJSON for the current map viewport. */
    public function getPublicEvents(): void
    {
        header('Cache-Control: no-store');
        $this->enforceIpRateLimit('spatial_events', 120, 1);
        if ((isset($_GET['search']) && !is_scalar($_GET['search'])) || (isset($_GET['category']) && !is_scalar($_GET['category']))) {
            ApiResponse::error('Filter pencarian tidak valid.', 'INVALID_FILTER', null, 422);
        }
        $search = trim((string) ($_GET['search'] ?? ''));
        $category = trim((string) ($_GET['category'] ?? ''));
        if (mb_strlen($search) > 120 || mb_strlen($category) > 100) {
            ApiResponse::error('Filter pencarian terlalu panjang.', 'INVALID_FILTER', null, 422);
        }

        $where = [
            "e.status_verifikasi = 'TERBIT'",
            "e.tanggal_selesai > NOW() - INTERVAL '1 day'",
            'e.deleted_at IS NULL',
            'e.location IS NOT NULL',
        ];
        $params = [];
        if ($category !== '' && mb_strtolower($category) !== 'semua') {
            $where[] = 'e.kategori ILIKE :category';
            $params['category'] = $category;
        }
        if ($search !== '') {
            $where[] = '(e.judul_event ILIKE :search_title OR e.deskripsi ILIKE :search_description OR e.nama_tempat ILIKE :search_place OR e.kota ILIKE :search_city)';
            $pattern = '%' . addcslashes($search, '%_\\') . '%';
            $params['search_title'] = $pattern;
            $params['search_description'] = $pattern;
            $params['search_place'] = $pattern;
            $params['search_city'] = $pattern;
        }

        $boundsKeys = ['south', 'west', 'north', 'east'];
        $boundsPresent = array_filter($boundsKeys, static fn(string $key): bool => isset($_GET[$key]) && $_GET[$key] !== '');
        if ($boundsPresent && count($boundsPresent) !== 4) {
            ApiResponse::error('Batas peta harus berisi south, west, north, dan east.', 'INVALID_BOUNDS', null, 422);
        }
        if (count($boundsPresent) === 4) {
            foreach ($boundsKeys as $key) {
                if (!is_scalar($_GET[$key])) {
                    ApiResponse::error('Batas peta tidak valid.', 'INVALID_BOUNDS', null, 422);
                }
            }
            $south = filter_var($_GET['south'], FILTER_VALIDATE_FLOAT);
            $west = filter_var($_GET['west'], FILTER_VALIDATE_FLOAT);
            $north = filter_var($_GET['north'], FILTER_VALIDATE_FLOAT);
            $east = filter_var($_GET['east'], FILTER_VALIDATE_FLOAT);
            if ($south === false || $west === false || $north === false || $east === false
                || !is_finite((float) $south) || !is_finite((float) $west) || !is_finite((float) $north) || !is_finite((float) $east)
                || $south < -90 || $north > 90 || $south >= $north
                || $west < -180 || $east > 180 || $west >= $east) {
                ApiResponse::error('Batas peta tidak valid.', 'INVALID_BOUNDS', null, 422);
            }
            $where[] = 'ST_Intersects(e.location, ST_MakeEnvelope(:west, :south, :east, :north, 4326)::geography)';
            $params['south'] = $south;
            $params['west'] = $west;
            $params['north'] = $north;
            $params['east'] = $east;
        }

        $sql = "SELECT e.id::text AS id, e.judul_event AS title, e.nama_tempat AS venue,
                       e.kota AS city, e.kategori AS category, e.tanggal_mulai AS starts_at,
                       ST_Y(e.location::geometry) AS latitude,
                       ST_X(e.location::geometry) AS longitude
                FROM events e
                WHERE " . implode(' AND ', $where) . '
                ORDER BY e.tanggal_mulai ASC, e.id ASC
                LIMIT 400';

        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            ApiResponse::success('Lokasi event publik berhasil diambil.', SpatialHelper::toFeatureCollection($rows), [
                'count' => count($rows),
                'limit' => 400,
            ]);
        } catch (Throwable $e) {
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            ApiResponse::error('Data peta belum tersedia. Pastikan migration spasial sudah diterapkan.', 'SPATIAL_DATA_UNAVAILABLE', null, 503);
        }
    }

    /** POST /api/spatial/nearby — coordinates are sent in the body, not the URL or stored. */
    public function findNearbyEvents(): void
    {
        header('Cache-Control: no-store');
        $this->enforceIpRateLimit('spatial_nearby', 30, 60);
        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            ApiResponse::error('Format permintaan tidak valid.', 'INVALID_JSON', null, 400);
        }

        try {
            $coordinates = SpatialHelper::parseCoordinates($input['latitude'] ?? null, $input['longitude'] ?? null);
        } catch (InvalidArgumentException $e) {
            ApiResponse::error($e->getMessage(), 'INVALID_COORDINATES', null, 422);
        }
        if ($coordinates === null) {
            ApiResponse::error('Lokasi referensi wajib diberikan.', 'LOCATION_REQUIRED', null, 422);
        }

        $radiusInput = $input['radius_km'] ?? 5;
        $radiusKm = (!is_scalar($radiusInput) || is_bool($radiusInput))
            ? false
            : filter_var($radiusInput, FILTER_VALIDATE_FLOAT);
        if ($radiusKm === false || !is_finite((float) $radiusKm) || $radiusKm < 1 || $radiusKm > 50) {
            ApiResponse::error('Radius pencarian harus antara 1 dan 50 kilometer.', 'INVALID_RADIUS', null, 422);
        }
        $search = trim(is_scalar($input['search'] ?? '') ? (string) ($input['search'] ?? '') : '');
        $category = trim(is_scalar($input['category'] ?? '') ? (string) ($input['category'] ?? '') : '');
        if (mb_strlen($search) > 120 || mb_strlen($category) > 100) {
            ApiResponse::error('Filter pencarian terlalu panjang.', 'INVALID_FILTER', null, 422);
        }

        $where = [
            "e.status_verifikasi = 'TERBIT'",
            "e.tanggal_selesai > NOW() - INTERVAL '1 day'",
            'e.deleted_at IS NULL',
            'e.location IS NOT NULL',
            'ST_DWithin(e.location, origin.point, :radius_meters)',
        ];
        $params = [
            'origin_lng' => $coordinates['longitude'],
            'origin_lat' => $coordinates['latitude'],
            'radius_meters' => (float) $radiusKm * 1000,
        ];
        if ($category !== '' && mb_strtolower($category) !== 'semua') {
            $where[] = 'e.kategori ILIKE :category';
            $params['category'] = $category;
        }
        if ($search !== '') {
            $where[] = '(e.judul_event ILIKE :search_title OR e.deskripsi ILIKE :search_description OR e.nama_tempat ILIKE :search_place OR e.kota ILIKE :search_city)';
            $pattern = '%' . addcslashes($search, '%_\\') . '%';
            $params['search_title'] = $pattern;
            $params['search_description'] = $pattern;
            $params['search_place'] = $pattern;
            $params['search_city'] = $pattern;
        }

        $sql = "WITH origin AS (
                    SELECT ST_SetSRID(ST_MakePoint(:origin_lng, :origin_lat), 4326)::geography AS point
                )
                SELECT e.id::text AS id, e.judul_event AS title, e.nama_tempat AS venue,
                       e.kota AS city, e.kategori AS category, e.tanggal_mulai AS starts_at,
                       ST_Y(e.location::geometry) AS latitude,
                       ST_X(e.location::geometry) AS longitude,
                       ST_Distance(e.location, origin.point) AS distance_m
                FROM events e CROSS JOIN origin
                WHERE " . implode(' AND ', $where) . '
                ORDER BY distance_m ASC, e.tanggal_mulai ASC, e.id ASC
                LIMIT 100';

        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            ApiResponse::success('Event dalam radius pencarian berhasil ditemukan.', [
                'type' => 'FeatureCollection',
                'features' => SpatialHelper::toFeatureCollection($rows)['features'],
                'count' => count($rows),
                'radius_km' => (float) $radiusKm,
            ]);
        } catch (Throwable $e) {
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            ApiResponse::error('Pencarian lokasi belum tersedia. Pastikan migration spasial sudah diterapkan.', 'SPATIAL_DATA_UNAVAILABLE', null, 503);
        }
    }

    /** Rate-limit anonymous spatial reads using REMOTE_ADDR only; forwarded headers are not trusted. */
    private function enforceIpRateLimit(string $type, int $maximum, int $windowMinutes): void
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        if (!filter_var($ip, FILTER_VALIDATE_IP)) { $ip = 'unknown'; }
        $identifier = hash('sha256', 'tixora:' . $type . ':' . $ip);
        try {
            $this->db->beginTransaction();
            $this->db->exec("SET LOCAL lock_timeout = '2s'");
            $lock = $this->db->prepare('SELECT pg_advisory_xact_lock(hashtext(:lock_key)::bigint)');
            $lock->execute(['lock_key' => $identifier . ':' . $type]);
            $count = $this->db->prepare("SELECT COUNT(*) FROM rate_limits WHERE identifier = :identifier AND attempt_type = :type AND created_at > clock_timestamp()::timestamp - make_interval(mins => CAST(:minutes AS integer))");
            $count->execute(['identifier' => $identifier, 'type' => $type, 'minutes' => (string) $windowMinutes]);
            if ((int) $count->fetchColumn() >= $maximum) {
                $this->db->rollBack();
                ApiResponse::error('Terlalu banyak permintaan peta. Tunggu beberapa saat lalu coba lagi.', 'SPATIAL_RATE_LIMITED', ['limit' => $maximum, 'window_minutes' => $windowMinutes], 429);
            }
            $insert = $this->db->prepare('INSERT INTO rate_limits (identifier, attempt_type, success, created_at) VALUES (:identifier, :type, TRUE, clock_timestamp()::timestamp)');
            $insert->execute(['identifier' => $identifier, 'type' => $type]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            ApiResponse::error('Pembatasan permintaan spasial sedang tidak tersedia.', 'SPATIAL_RATE_LIMIT_UNAVAILABLE', null, 503);
        }
    }

    /** POST /api/spatial/geocode — explicit venue search; no autocomplete. */
    public function searchVenue(): void
    {
        AuthHelper::checkRole(AuthHelper::ROLE_EVENT_OWNER);
        $this->enforceIpRateLimit('spatial_geocode', 30, 60);
        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            ApiResponse::error('Format permintaan tidak valid.', 'INVALID_JSON', null, 400);
        }
        $query = trim(is_scalar($input['query'] ?? '') ? (string) ($input['query'] ?? '') : '');
        if (mb_strlen($query) < 3 || mb_strlen($query) > 180 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $query)) {
            ApiResponse::error('Masukkan alamat atau nama tempat antara 3–180 karakter.', 'INVALID_GEOCODE_QUERY', null, 422);
        }
        if (!function_exists('curl_init')) {
            ApiResponse::error('Layanan pencarian alamat belum tersedia pada server ini.', 'GEOCODER_UNAVAILABLE', null, 503);
        }

        header('Cache-Control: no-store');
        $publicUrl = ConfigHelper::publicUrl();
        $normalized = mb_strtolower(preg_replace('/\s+/u', ' ', $query) ?? $query, 'UTF-8');
        $queryHash = hash('sha256', 'nominatim:id:' . $normalized);
        try {
            $cached = $this->db->prepare('SELECT results FROM spatial_geocode_cache WHERE query_hash = :hash AND expires_at > clock_timestamp()::timestamp');
            $cached->execute(['hash' => $queryHash]);
            $cachedResults = $cached->fetchColumn();
            if ($cachedResults !== false) {
                $decoded = is_array($cachedResults) ? $cachedResults : json_decode((string) $cachedResults, true);
                if (is_array($decoded)) {
                    ApiResponse::success('Hasil pencarian alamat dari cache.', ['results' => SpatialHelper::sanitizeGeocodeResults($decoded), 'cached' => true]);
                }
            }

            // Nominatim public policy: maximum one request per second per application.
            // Advisory transaction lock serializes misses across concurrent PHP workers.
            $this->db->beginTransaction();
            $this->db->exec("SET LOCAL lock_timeout = '2s'");
            $locked=$this->db->query("SELECT pg_try_advisory_xact_lock(772020)")->fetchColumn();
            if (!AuthHelper::isDatabaseBooleanTrue($locked)) {
                $this->db->rollBack();
                ApiResponse::error('Pencarian alamat sedang diproses. Coba lagi sebentar.', 'GEOCODER_RATE_LIMITED', ['retry_after_seconds'=>1], 429);
            }
            $cached = $this->db->prepare('SELECT results FROM spatial_geocode_cache WHERE query_hash = :hash AND expires_at > clock_timestamp()::timestamp');
            $cached->execute(['hash' => $queryHash]);
            $cachedResults = $cached->fetchColumn();
            if ($cachedResults !== false) {
                $this->db->commit();
                $decoded = is_array($cachedResults) ? $cachedResults : json_decode((string) $cachedResults, true);
                ApiResponse::success('Hasil pencarian alamat dari cache.', ['results' => is_array($decoded) ? SpatialHelper::sanitizeGeocodeResults($decoded) : [], 'cached' => true]);
            }

            $recentRequest = $this->db->query("SELECT EXISTS (SELECT 1 FROM rate_limits WHERE identifier = 'TIXORA_NOMINATIM' AND attempt_type = 'geocode' AND created_at > clock_timestamp()::timestamp - INTERVAL '1 second')")->fetchColumn();
            if (in_array(strtolower((string) $recentRequest), ['1', 't', 'true'], true)) {
                $this->db->rollBack();
                ApiResponse::error('Pencarian alamat sedang dibatasi. Tunggu sebentar lalu coba lagi.', 'GEOCODER_RATE_LIMITED', ['retry_after_seconds' => 1], 429);
            }
            // Keep the transaction advisory lock during the bounded provider request.
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            ApiResponse::error('Pencarian alamat belum dapat diproses. Silakan coba lagi.', 'GEOCODER_CACHE_UNAVAILABLE', null, 503);
        }

        $userAgent = 'TIXORA/1.0';
        if ($publicUrl !== '') {
            $parts = parse_url($publicUrl);
            if (is_array($parts) && !empty($parts['host']) && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['https', 'http'], true)) {
                $origin = strtolower((string) $parts['scheme']) . '://' . (string) $parts['host'] . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
                $userAgent .= ' (+' . $origin . ')';
            }
        }
        $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query([
            'q' => $query,
            'format' => 'jsonv2',
            'limit' => 5,
            'countrycodes' => 'id',
            'addressdetails' => 0,
        ], '', '&', PHP_QUERY_RFC3986);
        $ch = curl_init($url);
        if ($ch === false) {
            $this->db->rollBack();
            ApiResponse::error('Layanan pencarian alamat tidak dapat dimulai.', 'GEOCODER_UNAVAILABLE', null, 503);
        }
        $body = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
                if (strlen($body)+strlen($chunk)>1048576) return 0;
                $body.=$chunk; return strlen($chunk);
            },
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Accept-Language: id'],
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        // Record even failed provider attempts; release the global lock only after completion.
        try {
            $this->db->exec("INSERT INTO rate_limits (identifier, attempt_type, success, created_at) VALUES ('TIXORA_NOMINATIM', 'geocode', TRUE, clock_timestamp()::timestamp)");
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            ApiResponse::error('Pembatasan provider belum tersedia.', 'GEOCODER_CACHE_UNAVAILABLE', null, 503);
        }
        if ($response === false || $status !== 200) {
            AppLogger::error(__CLASS__, __FUNCTION__, null, ['http_status' => $status]);
            ApiResponse::error('Penyedia pencarian alamat sedang tidak tersedia. Pilih titik secara manual pada peta.', 'GEOCODER_PROVIDER_ERROR', null, 503);
        }
        try {
            $providerResults = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
            ApiResponse::error('Penyedia pencarian alamat mengirim respons yang tidak valid.', 'GEOCODER_INVALID_RESPONSE', null, 502);
        }
        if (!is_array($providerResults)) {
            ApiResponse::error('Penyedia pencarian alamat mengirim respons yang tidak valid.', 'GEOCODER_INVALID_RESPONSE', null, 502);
        }

        $results = SpatialHelper::sanitizeGeocodeResults($providerResults);

        try {
            $store = $this->db->prepare("INSERT INTO spatial_geocode_cache (query_hash, results, expires_at) VALUES (:hash, CAST(:results AS jsonb), clock_timestamp()::timestamp + make_interval(mins => CAST(:ttl AS integer))) ON CONFLICT (query_hash) DO UPDATE SET results = EXCLUDED.results, updated_at = clock_timestamp()::timestamp, expires_at = EXCLUDED.expires_at");
            $store->execute([
                'hash' => $queryHash,
                'ttl' => $results ? 43200 : 10,
                'results' => json_encode($results, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);
        } catch (Throwable $e) {
            // Cache failure must not hide an otherwise valid one-off provider response.
            AppLogger::error(__CLASS__, __FUNCTION__, $e);
        }
        ApiResponse::success('Pencarian alamat selesai.', ['results' => $results, 'cached' => false]);
    }

}
