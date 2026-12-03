<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once __DIR__ . '/../../api/helpers/BannerHelper.php';
require_once __DIR__ . '/../../api/helpers/SpatialHelper.php';
$db = ViewHelper::getDb();
PaymentHelper::ensureSchema($db);
PaymentHelper::expireOverdue($db);

$search = trim($_GET['search'] ?? '');
$kategori = trim($_GET['kategori'] ?? '');
$sortBy = trim($_GET['sortBy'] ?? 'terbaru');

$where = ["e.status_verifikasi = 'TERBIT'", "e.tanggal_selesai > NOW() - INTERVAL '1 day'"];
$params = [];
if ($kategori !== '' && strtolower($kategori) !== 'semua') {
    $where[] = 'e.kategori ILIKE :kategori';
    $params['kategori'] = $kategori;
}
if ($search !== '') {
    $where[] = '(e.judul_event ILIKE :search_title OR e.deskripsi ILIKE :search_description OR e.nama_tempat ILIKE :search_place OR e.kota ILIKE :search_city)';
    $pattern = '%' . addcslashes($search, '%_\\') . '%';
    $params['search_title'] = $pattern; $params['search_description'] = $pattern;
    $params['search_place'] = $pattern; $params['search_city'] = $pattern;
}
$whereSql = ' WHERE ' . implode(' AND ', $where);
$count = $db->prepare('SELECT COUNT(*) FROM events e' . $whereSql);
$count->execute($params);
$totalCount = (int) $count->fetchColumn();
$perPage = 24;
$page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
$totalPages = max(1, (int) ceil($totalCount / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;
$orderOpen = ($sortBy === 'terdekat') ? 'e.tanggal_mulai ASC, e.id ASC' : 'e.created_at DESC, e.id DESC';
$sql = "SELECT e.*, COALESCE(NULLIF(e.nama_penyelenggara, ''), u.nama) AS owner_nama,
               COALESCE(tc.total_pendaftar, 0) AS total_pendaftar, COALESCE(pc.harga_mulai, 0) AS harga_mulai
        FROM events e JOIN users u ON e.owner_id = u.id
        LEFT JOIN (SELECT event_id, COUNT(*) AS total_pendaftar FROM tickets
                   WHERE status_tiket <> 'BATAL' GROUP BY event_id) tc ON tc.event_id = e.id
        LEFT JOIN (SELECT event_id, MIN(harga) AS harga_mulai FROM ticket_categories GROUP BY event_id) pc ON pc.event_id = e.id
        {$whereSql}
        ORDER BY (e.tanggal_selesai <= NOW()) ASC, {$orderOpen}
        LIMIT {$perPage} OFFSET {$offset}";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$events = $stmt->fetchAll();

$categories = ['Semua', 'Seminar', 'Workshop', 'Konferensi', 'Kompetisi'];
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — Jelajah Acara</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/user/styles.css">
    <meta name="csrf-token" content="<?= htmlspecialchars(AuthHelper::generateCsrfToken(), ENT_QUOTES) ?>">
    <?php require PAGES_DIR . '_spatial-assets.php'; ?>
</head>

<body>
    <div class="frame">
        <?php ViewHelper::renderNavbar('jelajah'); ?>
        
        <?php if (isset($_GET['notfound'])): ?>
            <div class="alert alert-error" style="margin-bottom:16px">
                Acara yang Anda cari tidak ditemukan atau sudah tidak dipublikasikan.
            </div>
        <?php endif; ?>

        <main class="page-body tx-style-27072cba65">
            <div class="page-head tx-style-3e5bc306f6">
                <div>
                    <h1 class="page-title tx-style-b8ba206d8e">Jelajahi acara</h1>
                    <p class="page-subtitle tx-style-86c3bb25ab"><?= $totalCount ?> acara ditemukan</p>
                </div>
                <form method="GET" action="" class="tx-style-2acaf3b57e">
                    <?php if ($search): ?><input type="hidden" name="search"
                            value="<?= htmlspecialchars($search) ?>"><?php endif; ?>
                    <?php if ($kategori): ?><input type="hidden" name="kategori"
                            value="<?= htmlspecialchars($kategori) ?>"><?php endif; ?>
                    <label class="field-label tx-style-4bf93bf0d9">Urutkan</label>
                    <select name="sortBy" class="input" onchange="this.form.submit()">
                        <option value="terbaru" <?= $sortBy === 'terbaru' ? 'selected' : '' ?>>Terbaru</option>
                        <option value="terdekat" <?= $sortBy === 'terdekat' ? 'selected' : '' ?>>Jadwal Terdekat</option>
                    </select>
                </form>
            </div>

            <!-- Search Bar -->
            <form method="GET" action="" class="search-bar search-wide tx-style-19656c7ed0">
                <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" class="input"
                    placeholder="Cari acara, topik, atau penyelenggara..." style="border:none;flex:1;outline:none">
                <button type="submit" class="button button-large primary-button tx-style-2eda1daa91">Cari</button>
            </form>

            <!-- Kategori Chips -->
            <div class="chips-row tx-style-4adb1102f3">
                <?php foreach ($categories as $cat): ?>
                    <?php
                    $isActive = ($kategori === $cat) || ($cat === 'Semua' && empty($kategori));
                    $url = BASE_URL . '/jelajah-acara?' . http_build_query(array_merge($_GET, ['kategori' => ($cat === 'Semua' ? '' : $cat)]));
                    ?>
                    <a href="<?= $url ?>" class="chip <?= $isActive ? 'chip-active' : '' ?>"><?= $cat ?></a>
                <?php endforeach; ?>
            </div>

            <section class="card" style="margin:18px 0;padding:18px">
                <div style="display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap">
                    <div>
                        <h2 style="font-size:18px;margin:0 0 4px">Jelajahi event melalui peta</h2>
                        <p class="spatial-map-note" style="margin:0">Marker hanya menampilkan event terbit yang telah memiliki koordinat.</p>
                    </div>
                    <div class="spatial-toolbar" style="margin:0">
                        <label class="spatial-check"><input type="checkbox" data-spatial-heat-toggle> Heatmap</label>
                        <label class="field" for="spatial-radius" style="font-size:13px">Radius pencarian
                            <select id="spatial-radius" class="input" data-spatial-radius>
                                <option value="1">1 km</option><option value="5" selected>5 km</option>
                                <option value="10">10 km</option><option value="25">25 km</option><option value="50">50 km</option>
                            </select>
                        </label>
                        <button type="button" class="button primary-button" data-spatial-nearby-button>Cari event di sekitar saya</button>
                        <button type="button" class="button secondary-button" data-spatial-select-origin>Pilih titik pada peta</button>
                    </div>
                </div>
                <p class="spatial-status" data-spatial-nearby-status aria-live="polite"></p>
                <div class="tixora-map tixora-map--explore" data-spatial-events-map
                    data-base-url="<?= htmlspecialchars(BASE_URL, ENT_QUOTES) ?>"
                    data-endpoint="<?= htmlspecialchars(BASE_URL . '/api/spatial/events', ENT_QUOTES) ?>"
                    data-search="<?= htmlspecialchars($search, ENT_QUOTES) ?>"
                    data-category="<?= htmlspecialchars($kategori, ENT_QUOTES) ?>"
                    data-tile-url="<?= htmlspecialchars(SpatialHelper::tileUrl(), ENT_QUOTES) ?>"
                    data-tile-attribution="<?= htmlspecialchars(SpatialHelper::tileAttribution(), ENT_QUOTES) ?>"
                    aria-label="Peta eksplorasi event"></div>
                <div class="spatial-legend"><span><i class="spatial-dot"></i>Lokasi event</span><span>Cluster angka menunjukkan beberapa event yang berdekatan</span></div>
                <div class="spatial-nearby-results" data-spatial-nearby-results></div>
                <p class="spatial-map-note">Lokasi perangkat hanya digunakan ketika Anda menekan tombol pencarian sekitar. Koordinat tidak disimpan ke akun atau database.</p>
            </section>

            <!-- Event Cards Grid -->
            <div class="event-grid tx-style-4d14229815">
                <?php if (!empty($events)): ?>
                    <?php foreach ($events as $idx => $ev): ?>
                        <?php
                        $sisaKuota = max(0, (int) $ev['kuota'] - (int) $ev['total_pendaftar']);
                        $dateStr = date('d M Y', strtotime($ev['tanggal_mulai']));
                        $ditutup = ViewHelper::isEventClosed($ev);
                        ?>
                        <article class="event-card tx-style-30e741d98e<?= $ditutup ? ' event-card-closed' : '' ?>">
                            <?= BannerHelper::render($ev, 'card', ['style' => 'height:138px']) ?>
                            <div class="event-card-body">
                                <?php if ($ditutup): ?>
                                    <span class="badge badge-neutral"><span class="badge-dot"></span>Sudah ditutup</span>
                                <?php else: ?>
                                    <span class="badge badge-purple"><span class="badge-dot"></span>Akan datang</span>
                                <?php endif; ?>
                                <h3 class="event-card-title"><?= htmlspecialchars($ev['judul_event']) ?></h3>
                                <p class="event-card-meta"><?= $dateStr ?> · <?= htmlspecialchars($ev['nama_tempat']) ?></p>
                                <div class="event-card-footer tx-style-34c37090dc">
                                    <?php if ((float) $ev['harga_mulai'] > 0): ?>
                                        <b class="event-card-price">Mulai <?= PaymentHelper::rupiah($ev['harga_mulai']) ?></b>
                                    <?php else: ?>
                                        <b class="event-card-price price-free">Gratis</b>
                                    <?php endif; ?>
                                    <?php if (!$ditutup): ?>
                                        <span class="event-card-left">Sisa <?= $sisaKuota ?> kursi</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($ditutup): ?>
                                    <span class="button disabled-button closed-button" aria-disabled="true"
                                        style="width:100%;margin-top:12px;text-align:center;cursor:not-allowed">Pendaftaran
                                        Ditutup</span>
                                <?php else: ?>
                                    <a href="<?= BASE_URL ?>/detail-acara?id=<?= $ev['id'] ?>" class="button primary-button"
                                        style="width:100%;margin-top:12px;text-align:center">Detail &amp; Daftar</a>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="tx-style-31c91595c9">
                        <h3 class="tx-style-4b66864699">Tidak ada acara yang cocok</h3>
                        <p class="slate tx-style-87c136dfd0">Coba gunakan kata kunci pencarian atau kategori lain.</p>
                        <a href="<?= BASE_URL ?>/jelajah-acara" class="button secondary-button">Reset Filter</a>
                    </div>
                <?php endif; ?>
            </div>
            <?php if ($totalPages > 1): ?>
                <nav aria-label="Navigasi halaman acara" style="display:flex;justify-content:center;align-items:center;gap:12px;margin:24px 0">
                    <?php if ($page > 1): ?><a class="button secondary-button" href="?<?= htmlspecialchars(http_build_query(array_filter(['search'=>$search,'kategori'=>$kategori,'sortBy'=>$sortBy,'page'=>$page-1]))) ?>">Sebelumnya</a><?php endif; ?>
                    <span class="slate">Halaman <?= $page ?> dari <?= $totalPages ?> · <?= number_format($totalCount, 0, ',', '.') ?> acara</span>
                    <?php if ($page < $totalPages): ?><a class="button secondary-button" href="?<?= htmlspecialchars(http_build_query(array_filter(['search'=>$search,'kategori'=>$kategori,'sortBy'=>$sortBy,'page'=>$page+1]))) ?>">Berikutnya</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </main>

        <footer class="footer">
            <div class="container tx-style-a3d12b9b83">
                <div>
                    <div class="logo">
                        <img class="logo-img" src="<?= BASE_URL ?>/assets/logo.png" alt="Logo TIXORA">
                    </div>
                    <p class="footer-text">Platform acara dan tiket digital.</p>
                </div>
                <nav class="footer-links">
                    <a href="#">Bantuan</a>
                    <a href="#">Syarat &amp; ketentuan</a>
                    <a href="#">Kebijakan privasi</a>
                </nav>
            </div>
        </footer>
    </div>
    <script src="<?= BASE_URL ?>/assets/default-banner.js"></script>
</body>

</html>