<?php
declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once __DIR__ . '/../../api/helpers/SpatialHelper.php';
require_once __DIR__ . '/_helpers.php';

$db = ViewHelper::getDb();
$admin = ViewHelper::requireLogin(AuthHelper::ROLE_ADMIN);
$activePage = 'spatial';
$menungguCount = (int) $db->query("SELECT COUNT(*) FROM events WHERE deleted_at IS NULL AND status_verifikasi = 'MENUNGGU_TINJAUAN'")->fetchColumn();

$hasLocation = SpatialHelper::hasLocationColumn($db);
$summary = !$hasLocation ? [] : ($db->query(<<<'SQL'
    SELECT COUNT(*) AS total_non_deleted,
           COUNT(*) FILTER (WHERE location IS NOT NULL) AS with_location,
           COUNT(*) FILTER (WHERE location IS NULL) AS without_location,
           COUNT(DISTINCT NULLIF(BTRIM(kota), '')) AS city_count
    FROM events
    WHERE deleted_at IS NULL
SQL
)->fetch(PDO::FETCH_ASSOC) ?: []);

$cityRows = !$hasLocation ? [] : $db->query(<<<'SQL'
    SELECT BTRIM(kota) AS city, COUNT(*) AS total,
           COUNT(*) FILTER (WHERE location IS NOT NULL) AS mapped
    FROM events
    WHERE deleted_at IS NULL
      AND NULLIF(BTRIM(kota), '') IS NOT NULL
    GROUP BY BTRIM(kota)
    ORDER BY total DESC, city ASC
    LIMIT 12
SQL
)->fetchAll(PDO::FETCH_ASSOC);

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
                    <p class="page-subtitle">Pantau di mana saja acara terdaftar, apa pun statusnya, berdasarkan titik lokasi yang disimpan penyelenggara.</p>
                </div>
            </div>

            <div class="metrics">
                <div class="metric"><div class="metric-label">ACARA TERDAFTAR</div><div class="metric-value"><?= number_format($total, 0, ',', '.') ?></div></div>
                <div class="metric"><div class="metric-label">SUDAH BERTITIK LOKASI</div><div class="metric-value"><?= number_format($withLocation, 0, ',', '.') ?></div></div>
                <div class="metric"><div class="metric-label">BELUM BERTITIK</div><div class="metric-value metric-value-warning"><?= number_format($withoutLocation, 0, ',', '.') ?></div></div>
                <div class="metric"><div class="metric-label">CAKUPAN KOORDINAT</div><div class="metric-value"><?= number_format($coverage, 1, ',', '.') ?>%</div></div>
            </div>

            <div style="margin-bottom:20px">
                <?php require __DIR__ . '/_peta-admin.php'; ?>
            </div>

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