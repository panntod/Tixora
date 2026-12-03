<?php
declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once __DIR__ . '/../../api/helpers/SpatialHelper.php';
require_once __DIR__ . '/_helpers.php';

$db = ViewHelper::getDb();
$admin = ViewHelper::requireLogin(AuthHelper::ROLE_ADMIN);
$activePage = 'spatial';
$menungguCount = (int) $db->query("SELECT COUNT(*) FROM events WHERE status_verifikasi = 'MENUNGGU_TINJAUAN'")->fetchColumn();

$summary = $db->query(<<<'SQL'
    SELECT COUNT(*) AS total_non_deleted,
           COUNT(*) FILTER (WHERE location IS NOT NULL) AS with_location,
           COUNT(*) FILTER (WHERE location IS NULL) AS without_location,
           COUNT(DISTINCT NULLIF(BTRIM(kota), '')) AS city_count
    FROM events
    WHERE deleted_at IS NULL AND status_verifikasi IN ('TERBIT', 'SELESAI')
SQL
)->fetch(PDO::FETCH_ASSOC) ?: [];

$cityRows = $db->query(<<<'SQL'
    SELECT BTRIM(kota) AS city, COUNT(*) AS total,
           COUNT(*) FILTER (WHERE location IS NOT NULL) AS mapped
    FROM events
    WHERE deleted_at IS NULL AND status_verifikasi IN ('TERBIT', 'SELESAI')
      AND NULLIF(BTRIM(kota), '') IS NOT NULL
    GROUP BY BTRIM(kota)
    ORDER BY total DESC, city ASC
    LIMIT 12
SQL
)->fetchAll(PDO::FETCH_ASSOC);

$mapRows = $db->query(<<<'SQL'
    SELECT id::text AS id, judul_event AS title, nama_tempat AS venue,
           kota AS city, kategori AS category, tanggal_mulai AS starts_at,
           ST_Y(location::geometry) AS latitude,
           ST_X(location::geometry) AS longitude
    FROM events
    WHERE deleted_at IS NULL
      AND status_verifikasi IN ('TERBIT', 'SELESAI')
      AND location IS NOT NULL
    ORDER BY tanggal_mulai DESC, id DESC
    LIMIT 1000
SQL
)->fetchAll(PDO::FETCH_ASSOC);
$geoJson = SpatialHelper::toFeatureCollection($mapRows);
$geoJsonJson = json_encode($geoJson, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
if ($geoJsonJson === false) $geoJsonJson = '{"type":"FeatureCollection","features":[]}';

$withLocation = (int) ($summary['with_location'] ?? 0);
$withoutLocation = (int) ($summary['without_location'] ?? 0);
$total = $withLocation + $withoutLocation;
$coverage = $total > 0 ? round(($withLocation / $total) * 100, 1) : 0;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — Admin — Sebaran Event</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/admin/styles.css">
    <?php require PAGES_DIR . '_spatial-assets.php'; ?>
    <script src="<?= BASE_URL ?>/admin/responsive.js" defer></script>
</head>
<body>
<div class="frame">
    <div class="app">
        <?php require __DIR__ . '/_sidebar.php'; ?>
        <main class="main">
            <p class="crumb">Analitik / Sebaran event</p>
            <div class="head">
                <div>
                    <h1 class="page-title">Sebaran event</h1>
                    <p class="page-subtitle">Analisis lokasi event terbit dan selesai berdasarkan titik yang disimpan penyelenggara.</p>
                </div>
            </div>

            <div class="stats-grid" style="margin-bottom:20px">
                <div class="stat-card"><span class="stat-label">Event terbit/selesai</span><strong class="stat-value"><?= number_format($total, 0, ',', '.') ?></strong></div>
                <div class="stat-card"><span class="stat-label">Memiliki koordinat</span><strong class="stat-value"><?= number_format($withLocation, 0, ',', '.') ?></strong></div>
                <div class="stat-card"><span class="stat-label">Belum dipetakan</span><strong class="stat-value"><?= number_format($withoutLocation, 0, ',', '.') ?></strong></div>
                <div class="stat-card"><span class="stat-label">Cakupan koordinat</span><strong class="stat-value"><?= number_format($coverage, 1, ',', '.') ?>%</strong></div>
            </div>

            <section class="card" style="padding:18px;margin-bottom:20px">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
                    <div>
                        <h2 style="font-size:18px;margin:0 0 4px">Peta persebaran event</h2>
                        <p class="spatial-map-note" style="margin:0">Setiap titik mewakili satu event dengan koordinat valid. Aktifkan heatmap untuk melihat konsentrasi relatif.</p>
                    </div>
                    <label style="display:inline-flex;gap:8px;align-items:center;font-size:13px;font-weight:700">
                        <input type="checkbox" data-spatial-analytics-heat> Tampilkan heatmap
                    </label>
                </div>
                <div class="spatial-legend"><span><i class="spatial-dot"></i>Marker / cluster event</span><span><i class="spatial-dot spatial-dot--heat"></i>Kepadatan relatif</span></div>
                <div class="tixora-map tixora-map--analytics" data-spatial-analytics-map
                    data-geojson-id="spatial-analytics-data" data-base-url="<?= htmlspecialchars(BASE_URL, ENT_QUOTES) ?>"
                    data-tile-url="<?= htmlspecialchars(SpatialHelper::tileUrl(), ENT_QUOTES) ?>"
                    data-tile-attribution="<?= htmlspecialchars(SpatialHelper::tileAttribution(), ENT_QUOTES) ?>"
                    aria-label="Peta analitik spasial event"></div>
                <script type="application/json" id="spatial-analytics-data"><?= $geoJsonJson ?></script>
                <p class="spatial-map-note">Data yang ditampilkan: <?= count($geoJson['features']) ?> lokasi (maksimum 1.000 titik per tampilan). Heatmap adalah visualisasi kepadatan event, bukan jumlah peserta atau akurasi statistik wilayah.</p>
            </section>

            <section class="card" style="padding:18px">
                <h2 style="font-size:18px;margin:0 0 12px">Distribusi berdasarkan kota</h2>
                <?php if ($cityRows): ?>
                    <div style="overflow-x:auto">
                        <table class="spatial-city-list">
                            <thead><tr><th>KOTA</th><th>JUMLAH EVENT</th><th>TERPETAKAN</th></tr></thead>
                            <tbody>
                            <?php foreach ($cityRows as $row): ?>
                                <tr><td><?= htmlspecialchars((string) $row['city']) ?></td><td><?= (int) $row['total'] ?></td><td><?= (int) $row['mapped'] ?></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="spatial-map-note">Belum tersedia data event untuk analisis wilayah.</p>
                <?php endif; ?>
            </section>
        </main>
    </div>
</div>
</body>
</html>
