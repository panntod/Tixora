<?php
declare(strict_types=1);

/** Utilities for validated WGS84 coordinates and configurable map presentation. */
final class SpatialHelper
{
    /**
     * @return array{latitude:float,longitude:float}|null
     * @throws InvalidArgumentException
     */
    public static function parseCoordinates(mixed $latitude, mixed $longitude): ?array
    {
        if (is_bool($latitude) || is_bool($longitude)
            || ($latitude !== null && !is_scalar($latitude))
            || ($longitude !== null && !is_scalar($longitude))) {
            throw new InvalidArgumentException('Latitude dan longitude harus berupa angka, bukan nilai boolean atau struktur data.');
        }
        $lat = is_scalar($latitude) ? trim((string) $latitude) : '';
        $lng = is_scalar($longitude) ? trim((string) $longitude) : '';

        if ($lat === '' && $lng === '') {
            return null;
        }
        if ($lat === '' || $lng === '' || !is_numeric($lat) || !is_numeric($lng)) {
            throw new InvalidArgumentException('Latitude dan longitude harus diisi berpasangan dengan angka yang valid.');
        }

        $latValue = (float) $lat;
        $lngValue = (float) $lng;
        if (!is_finite($latValue) || !is_finite($lngValue)
            || $latValue < -90 || $latValue > 90
            || $lngValue < -180 || $lngValue > 180) {
            throw new InvalidArgumentException('Koordinat berada di luar rentang WGS84 yang diizinkan.');
        }

        return ['latitude' => $latValue, 'longitude' => $lngValue];
    }

    /**
     * Apakah kolom events.location (migrasi 020, butuh PostGIS) sudah ada di database ini?
     * Hasil di-cache per request. Dipakai agar fitur lokasi bersifat opsional dan tidak
     * membuat penyimpanan acara gagal ketika migrasi spasial belum dijalankan.
     */
    public static function hasLocationColumn(PDO $db): bool
    {
        static $byConnection = null;
        $byConnection ??= new WeakMap();
        if (isset($byConnection[$db])) return $byConnection[$db];
        try {
            $stmt = $db->query("SELECT 1 FROM information_schema.columns
                                WHERE table_schema = current_schema() AND table_name = 'events' AND column_name = 'location'");
            $cache = (bool) $stmt->fetchColumn();
        } catch (Throwable $e) {
            $cache = false;
        }
        if (!$cache) {
            error_log('[TIXORA] Kolom events.location belum ada. Jalankan: php bin/migrate.php (butuh ekstensi PostGIS).');
        }
        return $byConnection[$db] = $cache;
    }

    /** Ekspresi SQL titik lokasi dari parameter :has_location, :longitude, :latitude. */
    public static function pointSql(): string
    {
        return 'CASE WHEN CAST(:has_location AS integer) = 1 THEN ST_SetSRID(ST_MakePoint(CAST(:longitude AS double precision), CAST(:latitude AS double precision)), 4326)::geography ELSE NULL END';
    }

    public static function tileUrl(): string
    {
        require_once __DIR__ . '/ConfigHelper.php';
        $configured = trim(ConfigHelper::raw('TIXORA_MAP_TILE_URL') ?? '');
        if ($configured === '') {
            return 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
        }
        if (!str_contains($configured, '{z}') || !str_contains($configured, '{x}') || !str_contains($configured, '{y}')) {
            return 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
        }
        $scheme = strtolower((string) parse_url($configured, PHP_URL_SCHEME));
        $host = (string) parse_url($configured, PHP_URL_HOST);
        if ($host === '' || !in_array($scheme, ['https', 'http'], true) || preg_match('/[\x00-\x20\x7f]/', $configured) || parse_url($configured, PHP_URL_USER) !== null || parse_url($configured, PHP_URL_PASS) !== null) {
            return 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
        }
        require_once __DIR__ . '/ConfigHelper.php';
        $appEnv = ConfigHelper::environment();
        if ((in_array($appEnv, ['production', 'staging'], true) || ConfigHelper::httpsRequest()) && $scheme !== 'https') {
            return 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
        }
        return $configured;
    }

    public static function tileAttribution(): string
    {
        require_once __DIR__ . '/ConfigHelper.php';
        $attribution = trim(ConfigHelper::raw('TIXORA_MAP_ATTRIBUTION') ?? '');
        // Attribution is intentionally plain text; user-provided HTML is never interpreted.
        return $attribution !== '' ? $attribution : '© OpenStreetMap contributors';
    }

    /** Validate both provider and persisted cache payloads before returning them. */
    public static function sanitizeGeocodeResults(array $rows): array
    {
        $results=[];
        foreach (array_slice($rows,0,5) as $row) {
            if (!is_array($row)) continue;
            try { $point=self::parseCoordinates($row['latitude']??$row['lat']??null,$row['longitude']??$row['lon']??null); }
            catch (InvalidArgumentException) { continue; }
            $label=$row['label']??$row['display_name']??null; $type=$row['type']??'';
            if (!$point || !is_string($label) || !is_string($type) || trim($label)==='' || !preg_match('//u',$label) || !preg_match('//u',$type)) continue;
            $cut=static fn(string $v,int $n):string=>function_exists('mb_substr')?mb_substr($v,0,$n,'UTF-8'):substr($v,0,$n);
            $label=$cut(trim($label),500); $type=$cut($type,80);
            if (!preg_match('//u',$label) || !preg_match('//u',$type)) continue;
            $results[]=$point+['label'=>$label,'type'=>$type];
        }
        return $results;
    }

    /** @param array<int,array<string,mixed>> $rows
     *  @return array{type:string,features:array<int,array<string,mixed>>}
     */
    public static function toFeatureCollection(array $rows): array
    {
        $features = [];
        foreach ($rows as $row) {
            if (!isset($row['latitude'], $row['longitude']) || !is_numeric($row['latitude']) || !is_numeric($row['longitude'])) {
                continue;
            }
            $lat = (float) $row['latitude'];
            $lng = (float) $row['longitude'];
            if (!is_finite($lat) || !is_finite($lng) || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
                continue;
            }
            $properties = $row;
            unset($properties['latitude'], $properties['longitude']);
            if (isset($properties['distance_m']) && $properties['distance_m'] !== null) {
                $properties['distance_m'] = (float) $properties['distance_m'];
            }
            $features[] = [
                'type' => 'Feature',
                'geometry' => ['type' => 'Point', 'coordinates' => [$lng, $lat]],
                'properties' => $properties,
            ];
        }
        return ['type' => 'FeatureCollection', 'features' => $features];
    }
}