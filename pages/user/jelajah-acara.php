<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once __DIR__ . '/../../api/helpers/BannerHelper.php';
require_once __DIR__ . '/../../api/helpers/SpatialHelper.php';
$db = ViewHelper::getDb();
PaymentHelper::ensureSchema($db);

$search = (isset($_GET['search']) && is_scalar($_GET['search'])) ? trim((string) $_GET['search']) : '';
$sortBy = (($_GET['sortBy'] ?? '') === 'terdekat') ? 'terdekat' : 'terbaru';

// ---------- Baca filter dari URL (semua divalidasi, hanya nilai yang dikenal yang dipakai) ----------
$listParam = static function (string $key, int $max = 30): array {
    $raw = $_GET[$key] ?? [];
    if (!is_array($raw)) {
        $raw = [$raw];
    }
    $out = [];
    foreach ($raw as $v) {
        if (!is_scalar($v)) {
            continue;
        }
        $v = trim((string) $v);
        if ($v === '' || mb_strtolower($v) === 'semua' || mb_strlen($v) > 100) {
            continue;
        }
        $out[mb_strtolower($v)] = $v;
    }
    return array_slice(array_values($out), 0, $max);
};
$scalarParam = static function (string $key): string {
    return (isset($_GET[$key]) && is_scalar($_GET[$key])) ? trim((string) $_GET[$key]) : '';
};

$kategoriSel = $listParam('kategori');   // ?kategori=Seminar (dari beranda) maupun kategori[]=...
$kotaSel = $listParam('kota');
$waktuSel = array_values(array_intersect(['pagi', 'siang', 'malam'], array_map('mb_strtolower', $listParam('waktu', 3))));

$tanggalOptions = [
    '' => 'Semua Tanggal', 'hari_ini' => 'Hari ini', 'besok' => 'Besok', 'pekan_ini' => 'Pekan Ini',
    'akhir_pekan_ini' => 'Akhir Pekan Ini', 'pekan_depan' => 'Pekan Depan',
    'akhir_pekan_depan' => 'Akhir Pekan Depan', 'bulan_ini' => 'Bulan Ini', 'pilih' => 'Pilih Tanggal',
];
$waktuOptions = ['pagi' => 'Pagi (05.00 - 10.00)', 'siang' => 'Siang (10.00 - 16.00)', 'malam' => 'Malam (16.00 - 05.00)'];
$hargaOptions = [
    '' => 'Semua harga', 'gratis' => 'Gratis', 'lt100' => 'Di bawah Rp100.000',
    '100-250' => 'Rp100.000 - Rp250.000', '250-500' => 'Rp251.000 - Rp500.000', 'gt500' => 'Di atas Rp500.000',
];
$jarakOptions = [5, 10, 20, 40];

$tanggal = $scalarParam('tanggal');
if (!isset($tanggalOptions[$tanggal])) {
    $tanggal = '';
}
$parseDate = static function (string $v): ?DateTimeImmutable {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    $err = DateTimeImmutable::getLastErrors();
    return ($d && (!$err || ($err['warning_count'] + $err['error_count']) === 0)) ? $d : null;
};
$tglDariRaw = $scalarParam('tgl_dari');
$tglSampaiRaw = $scalarParam('tgl_sampai');
$harga = $scalarParam('harga');
if (!isset($hargaOptions[$harga])) {
    $harga = '';
}

$lokasiMode = $scalarParam('lokasi_mode');
if (!in_array($lokasiMode, ['jarak', 'wilayah'], true)) {
    $lokasiMode = $kotaSel ? 'wilayah' : '';
}
$jarak = (int) $scalarParam('jarak');
if (!in_array($jarak, $jarakOptions, true)) {
    $jarak = 0;
}
$origin = null;
try {
    $origin = SpatialHelper::parseCoordinates($_GET['lat'] ?? null, $_GET['lng'] ?? null);
} catch (InvalidArgumentException $e) {
    $origin = null;
}
$jarakAktif = $lokasiMode === 'jarak' && $jarak > 0 && $origin !== null && SpatialHelper::hasLocationColumn($db);

// ---------- Susun WHERE ----------
$where = ["e.status_verifikasi = 'TERBIT' AND e.deleted_at IS NULL", "e.tanggal_selesai > NOW() - INTERVAL '1 day'"];
$params = [];

if ($kategoriSel) {
    $ph = [];
    foreach ($kategoriSel as $i => $k) {
        $ph[] = ':kat' . $i;
        $params['kat' . $i] = mb_strtolower($k);
    }
    $where[] = 'LOWER(BTRIM(e.kategori)) IN (' . implode(',', $ph) . ')';
}
if ($search !== '') {
    $where[] = '(e.judul_event ILIKE :search_title OR e.deskripsi ILIKE :search_description OR e.nama_tempat ILIKE :search_place OR e.kota ILIKE :search_city)';
    $pattern = '%' . addcslashes($search, '%_\\') . '%';
    $params['search_title'] = $pattern; $params['search_description'] = $pattern;
    $params['search_place'] = $pattern; $params['search_city'] = $pattern;
}
if ($lokasiMode === 'wilayah' && $kotaSel) {
    $ph = [];
    foreach ($kotaSel as $i => $k) {
        $ph[] = ':kota' . $i;
        $params['kota' . $i] = mb_strtolower($k);
    }
    $where[] = 'LOWER(BTRIM(e.kota)) IN (' . implode(',', $ph) . ')';
}
if ($jarakAktif) {
    $where[] = 'e.location IS NOT NULL AND ST_DWithin(e.location, ST_SetSRID(ST_MakePoint(:origin_lng, :origin_lat), 4326)::geography, :radius_m)';
    $params['origin_lng'] = $origin['longitude'];
    $params['origin_lat'] = $origin['latitude'];
    $params['radius_m'] = $jarak * 1000;
}

// Tanggal: acara dianggap cocok bila jadwalnya bersinggungan dengan rentang yang dipilih
$rentang = null;
if ($tanggal !== '') {
    $today = new DateTimeImmutable('today');
    $dow = (int) $today->format('N');
    $sunThis = $today->modify('+' . (7 - $dow) . ' days');
    $satThis = $sunThis->modify('-1 day');
    $monNext = $sunThis->modify('+1 day');
    $sunNext = $monNext->modify('+6 days');
    $satNext = $sunNext->modify('-1 day');
    switch ($tanggal) {
        case 'hari_ini': $rentang = [$today, $today]; break;
        case 'besok': $rentang = [$today->modify('+1 day'), $today->modify('+1 day')]; break;
        case 'pekan_ini': $rentang = [$today, $sunThis]; break;
        case 'akhir_pekan_ini': $rentang = [max($satThis, $today), $sunThis]; break;
        case 'pekan_depan': $rentang = [$monNext, $sunNext]; break;
        case 'akhir_pekan_depan': $rentang = [$satNext, $sunNext]; break;
        case 'bulan_ini': $rentang = [$today, new DateTimeImmutable('last day of this month')]; break;
        case 'pilih':
            $dari = $parseDate($tglDariRaw);
            $sampai = $parseDate($tglSampaiRaw);
            if ($dari || $sampai) {
                $dari = $dari ?? $today;
                $sampai = $sampai ?? $dari;
                $rentang = $dari <= $sampai ? [$dari, $sampai] : [$sampai, $dari];
            }
            break;
    }
}
if ($rentang) {
    $where[] = 'e.tanggal_mulai < :tgl_end AND e.tanggal_selesai >= :tgl_start';
    $params['tgl_start'] = $rentang[0]->format('Y-m-d 00:00:00');
    $params['tgl_end'] = $rentang[1]->modify('+1 day')->format('Y-m-d 00:00:00');
}

if ($waktuSel) {
    $jam = 'EXTRACT(HOUR FROM e.tanggal_mulai)';
    $map = [
        'pagi' => "($jam >= 5 AND $jam < 10)",
        'siang' => "($jam >= 10 AND $jam < 16)",
        'malam' => "($jam >= 16 OR $jam < 5)",
    ];
    $where[] = '(' . implode(' OR ', array_map(static fn ($w) => $map[$w], $waktuSel)) . ')';
}

$hargaExpr = 'COALESCE(pc.harga_mulai, 0)';
$hargaSql = [
    'gratis' => "$hargaExpr = 0",
    'lt100' => "$hargaExpr > 0 AND $hargaExpr < 100000",
    '100-250' => "$hargaExpr >= 100000 AND $hargaExpr <= 250000",
    '250-500' => "$hargaExpr > 250000 AND $hargaExpr <= 500000",
    'gt500' => "$hargaExpr > 500000",
];
if ($harga !== '') {
    $where[] = '(' . $hargaSql[$harga] . ')';
}

$whereSql = ' WHERE ' . implode(' AND ', $where);
$priceJoin = 'LEFT JOIN (SELECT event_id, MIN(harga) AS harga_mulai FROM ticket_categories GROUP BY event_id) pc ON pc.event_id = e.id';
$count = $db->prepare('SELECT COUNT(*) FROM events e ' . $priceJoin . $whereSql);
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
        LEFT JOIN (SELECT t.event_id, COUNT(*) AS total_pendaftar FROM tickets t JOIN events ev ON ev.id=t.event_id LEFT JOIN payments p ON p.ticket_id=t.id
                   WHERE " . PaymentHelper::OCCUPIED_SQL . " GROUP BY t.event_id) tc ON tc.event_id = e.id
        {$priceJoin}
        {$whereSql}
        ORDER BY (e.tanggal_selesai <= NOW()) ASC, {$orderOpen}
        LIMIT {$perPage} OFFSET {$offset}";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$events = $stmt->fetchAll();

// ---------- Pilihan di panel filter (sesuai data project) ----------
$categories = ['Seminar', 'Workshop', 'Konferensi', 'Kompetisi'];
$wilayahList = [];
try {
    foreach ($db->query("SELECT DISTINCT BTRIM(kategori) FROM events WHERE deleted_at IS NULL AND status_verifikasi = 'TERBIT' AND NULLIF(BTRIM(kategori), '') IS NOT NULL ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $k) {
        if (!in_array(mb_strtolower((string) $k), array_map('mb_strtolower', $categories), true)) {
            $categories[] = (string) $k;
        }
    }
    $wilayahList = $db->query("SELECT BTRIM(kota) AS kota, COUNT(*) AS total FROM events
                               WHERE deleted_at IS NULL AND status_verifikasi = 'TERBIT' AND tanggal_selesai > NOW() - INTERVAL '1 day' AND NULLIF(BTRIM(kota), '') IS NOT NULL
                               GROUP BY BTRIM(kota) ORDER BY total DESC, kota ASC LIMIT 40")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    error_log('[TIXORA] pilihan filter jelajah: ' . $e->getMessage());
}
foreach ($kotaSel as $k) {
    if (!in_array(mb_strtolower($k), array_map('mb_strtolower', $wilayahList), true)) {
        array_unshift($wilayahList, $k);
    }
}
$isCat = static fn (string $c): bool => in_array(mb_strtolower($c), array_map('mb_strtolower', $kategoriSel), true);
$isKota = static fn (string $c): bool => in_array(mb_strtolower($c), array_map('mb_strtolower', $kotaSel), true);

// Penanda filter aktif (untuk chip & badge)
$aktif = [
    'kategori' => count($kategoriSel),
    'lokasi' => ($lokasiMode === 'wilayah' && $kotaSel) ? count($kotaSel) : ($jarakAktif ? 1 : 0),
    'tanggal' => $tanggal !== '' ? 1 : 0,
    'waktu' => count($waktuSel),
    'harga' => $harga !== '' ? 1 : 0,
];
$totalAktif = array_sum($aktif);

// Input hidden agar filter tetap terbawa saat form pencarian / urutan dikirim
$hiddenFilters = static function (array $skip = []) use ($kategoriSel, $kotaSel, $waktuSel, $lokasiMode, $jarak, $jarakAktif, $origin, $tanggal, $tglDariRaw, $tglSampaiRaw, $harga, $search, $sortBy): void {
    $out = [];
    $add = static function (string $n, string $v) use (&$out): void {
        $out[] = '<input type="hidden" name="' . htmlspecialchars($n, ENT_QUOTES) . '" value="' . htmlspecialchars($v, ENT_QUOTES) . '">';
    };
    foreach ($kategoriSel as $v) { $add('kategori[]', $v); }
    foreach ($kotaSel as $v) { $add('kota[]', $v); }
    foreach ($waktuSel as $v) { $add('waktu[]', $v); }
    if ($lokasiMode !== '') { $add('lokasi_mode', $lokasiMode); }
    if ($jarakAktif) { $add('jarak', (string) $jarak); $add('lat', (string) $origin['latitude']); $add('lng', (string) $origin['longitude']); }
    if ($tanggal !== '') { $add('tanggal', $tanggal); }
    if ($tanggal === 'pilih') { if ($tglDariRaw !== '') { $add('tgl_dari', $tglDariRaw); } if ($tglSampaiRaw !== '') { $add('tgl_sampai', $tglSampaiRaw); } }
    if ($harga !== '') { $add('harga', $harga); }
    if ($search !== '' && !in_array('search', $skip, true)) { $add('search', $search); }
    if ($sortBy !== 'terbaru' && !in_array('sortBy', $skip, true)) { $add('sortBy', $sortBy); }
    echo implode("\n", $out);
};
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — Jelajah Acara</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/user/styles.css">
    <meta name="csrf-token" content="<?= htmlspecialchars(AuthHelper::generateCsrfToken(), ENT_QUOTES) ?>">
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
                    <?php $hiddenFilters(['sortBy']); ?>
                    <label class="field-label tx-style-4bf93bf0d9">Urutkan</label>
                    <select name="sortBy" class="input" onchange="this.form.submit()">
                        <option value="terbaru" <?= $sortBy === 'terbaru' ? 'selected' : '' ?>>Terbaru</option>
                        <option value="terdekat" <?= $sortBy === 'terdekat' ? 'selected' : '' ?>>Jadwal Terdekat</option>
                    </select>
                </form>
            </div>

            <!-- Search Bar -->
            <form method="GET" action="" class="search-bar search-wide tx-style-19656c7ed0">
                <?php $hiddenFilters(['search']); ?>
                <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" class="input"
                    placeholder="Cari acara, topik, atau penyelenggara..." style="border:none;flex:1;outline:none">
                <button type="submit" class="button button-large primary-button tx-style-2eda1daa91">Cari</button>
            </form>

            <!-- Bar filter: tiap chip membuka panel filter (bottom sheet) pada menu yang sesuai -->
            <?php
            $peta = ['search' => $search, 'kategori' => $kategoriSel[0] ?? ''];
            $petaUrl = BASE_URL . '/peta-acara' . (array_filter($peta) ? '?' . http_build_query(array_filter($peta)) : '');
            $chipLabels = ['kategori' => 'Kategori', 'lokasi' => 'Lokasi', 'tanggal' => 'Tanggal', 'waktu' => 'Waktu', 'harga' => 'Harga'];
            $chev = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
            ?>
            <div class="fl-bar-wrap" data-fl-bar-wrap>
            <div class="fl-bar" role="toolbar" aria-label="Filter acara">
                <button type="button" class="fl-chip fl-chip-icon<?= $totalAktif ? ' is-set' : '' ?>" data-fl-open="kategori" aria-label="Buka semua filter">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/></svg>
                    <?php if ($totalAktif): ?><span class="fl-badge"><?= $totalAktif ?></span><?php endif; ?>
                </button>
                <?php foreach ($chipLabels as $key => $label): ?>
                    <button type="button" class="fl-chip<?= $aktif[$key] ? ' is-set' : '' ?>" data-fl-open="<?= $key ?>">
                        <?= $label ?><?php if ($aktif[$key] > 1): ?> <span class="fl-badge"><?= $aktif[$key] ?></span><?php endif; ?> <?= $chev ?>
                    </button>
                <?php endforeach; ?>
                <?php if ($totalAktif): ?>
                    <a class="fl-chip fl-chip-clear" href="<?= BASE_URL ?>/jelajah-acara<?= $search !== '' ? '?' . htmlspecialchars(http_build_query(['search' => $search])) : '' ?>">Hapus filter</a>
                <?php endif; ?>
                <a class="fl-chip fl-chip-map" href="<?= htmlspecialchars($petaUrl) ?>">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21s7-6.2 7-11.5A7 7 0 0 0 5 9.5C5 14.8 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/></svg>
                    Lihat peta
                </a>
            </div>
            </div>

            <!-- Event Cards Grid -->
            <div class="event-grid tx-style-4d14229815">
                <?php if (!empty($events)): ?>
                    <?php foreach ($events as $idx => $ev): ?>
                        <?php
                        $sisaKuota = max(0, (int) $ev['kuota'] - (int) $ev['total_pendaftar']);
                        $dateStr = date('d M Y', strtotime($ev['tanggal_mulai']));
                        $ditutup = ViewHelper::isEventClosed($ev);
                        $penuh = !$ditutup && $sisaKuota <= 0;   // kuota habis: kartu abu-abu, pendaftaran ditutup
                        $nonaktif = $ditutup || $penuh;
                        ?>
                        <article class="event-card tx-style-30e741d98e<?= $nonaktif ? ' event-card-closed' : '' ?>">
                            <?= BannerHelper::render($ev, 'card', ['style' => 'height:138px']) ?>
                            <div class="event-card-body">
                                <?php if ($ditutup): ?>
                                    <span class="badge badge-neutral"><span class="badge-dot"></span>Sudah ditutup</span>
                                <?php elseif ($penuh): ?>
                                    <span class="badge badge-neutral"><span class="badge-dot"></span>Kuota penuh</span>
                                <?php else: ?>
                                    <span class="badge badge-purple"><span class="badge-dot"></span>Akan datang</span>
                                <?php endif; ?>
                                <h3 class="event-card-title"><?= htmlspecialchars($ev['judul_event']) ?></h3>
                                <?php ViewHelper::renderEventCardMeta($ev); ?>
                                <div class="event-card-footer tx-style-34c37090dc">
                                    <?php if ((float) $ev['harga_mulai'] > 0): ?>
                                        <b class="event-card-price">Mulai <?= PaymentHelper::rupiah($ev['harga_mulai']) ?></b>
                                    <?php else: ?>
                                        <b class="event-card-price price-free">Gratis</b>
                                    <?php endif; ?>
                                </div>
                                <?php if ($ditutup): ?>
                                    <span class="button disabled-button closed-button" aria-disabled="true"
                                        style="width:100%;margin-top:12px;text-align:center;cursor:not-allowed">Pendaftaran
                                        Ditutup</span>
                                <?php elseif ($penuh): ?>
                                    <span class="button disabled-button closed-button" aria-disabled="true"
                                        style="width:100%;margin-top:12px;text-align:center;cursor:not-allowed">Pendaftaran Penuh</span>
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
                        <p class="slate tx-style-87c136dfd0">Coba gunakan kata kunci pencarian atau ubah filter.</p>
                        <a href="<?= BASE_URL ?>/jelajah-acara" class="button secondary-button">Reset Filter</a>
                    </div>
                <?php endif; ?>
            </div>
            <?php if ($totalPages > 1): ?>
                <nav aria-label="Navigasi halaman acara" style="display:flex;justify-content:center;align-items:center;gap:12px;margin:24px 0">
                    <?php if ($page > 1): ?><a class="button secondary-button" href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['page' => $page - 1]))) ?>">Sebelumnya</a><?php endif; ?>
                    <span class="slate">Halaman <?= $page ?> dari <?= $totalPages ?> · <?= number_format($totalCount, 0, ',', '.') ?> acara</span>
                    <?php if ($page < $totalPages): ?><a class="button secondary-button" href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['page' => $page + 1]))) ?>">Berikutnya</a><?php endif; ?>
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

    <!-- ===== Panel filter (bottom sheet di ponsel, dialog di layar lebar) ===== -->
    <div class="fl-overlay" id="fl-overlay" hidden></div>
    <div class="fl-sheet" id="fl-sheet" role="dialog" aria-modal="true" aria-labelledby="fl-title" hidden>
        <div class="fl-handle" aria-hidden="true"></div>
        <div class="fl-head">
            <h2 class="fl-title" id="fl-title">Filter</h2>
            <button type="button" class="fl-close" data-fl-close aria-label="Tutup filter">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
            </button>
        </div>
        <form method="GET" action="<?= BASE_URL ?>/jelajah-acara" class="fl-form" id="fl-form">
            <?php if ($search !== ''): ?><input type="hidden" name="search" value="<?= htmlspecialchars($search, ENT_QUOTES) ?>"><?php endif; ?>
            <?php if ($sortBy !== 'terbaru'): ?><input type="hidden" name="sortBy" value="<?= htmlspecialchars($sortBy, ENT_QUOTES) ?>"><?php endif; ?>
            <div class="fl-body">
                <div class="fl-tabs" role="tablist" aria-label="Jenis filter">
                    <?php foreach ($chipLabels as $key => $label): ?>
                        <button type="button" class="fl-tab" role="tab" data-fl-tab="<?= $key ?>" aria-selected="false"><?= $label ?></button>
                    <?php endforeach; ?>
                </div>
                <div class="fl-panels">
                    <!-- Kategori -->
                    <section class="fl-panel" data-fl-panel="kategori" role="tabpanel" hidden>
                        <h3 class="fl-panel-title">Kategori</h3>
                        <input type="search" class="input fl-search" placeholder="Cari kategori" aria-label="Cari kategori" data-fl-search="[data-fl-item]">
                        <div class="fl-pills">
                            <?php foreach ($categories as $c): ?>
                                <label class="fl-pill" data-fl-item data-text="<?= htmlspecialchars(mb_strtolower($c), ENT_QUOTES) ?>">
                                    <input type="checkbox" name="kategori[]" value="<?= htmlspecialchars($c, ENT_QUOTES) ?>"<?= $isCat($c) ? ' checked' : '' ?>>
                                    <span><?= htmlspecialchars($c) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <!-- Lokasi -->
                    <section class="fl-panel" data-fl-panel="lokasi" role="tabpanel" hidden>
                        <h3 class="fl-panel-title">Lokasi</h3>
                        <label class="fl-radio">
                            <input type="radio" name="lokasi_mode" value="jarak"<?= $lokasiMode === 'jarak' ? ' checked' : '' ?>>
                            <span>Berdasarkan Jarak</span>
                        </label>
                        <div class="fl-pills fl-pills-inline">
                            <?php foreach ($jarakOptions as $km): ?>
                                <label class="fl-pill">
                                    <input type="radio" name="jarak" value="<?= $km ?>"<?= $jarak === $km ? ' checked' : '' ?>>
                                    <span>&lt; <?= $km ?> km</span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <input type="hidden" name="lat" value="<?= $origin ? htmlspecialchars((string) $origin['latitude'], ENT_QUOTES) : '' ?>" data-fl-lat>
                        <input type="hidden" name="lng" value="<?= $origin ? htmlspecialchars((string) $origin['longitude'], ENT_QUOTES) : '' ?>" data-fl-lng>
                        <p class="fl-note" data-fl-geo-status aria-live="polite"><?= $origin ? 'Memakai lokasi perangkat Anda.' : 'Lokasi perangkat dipakai hanya untuk mencari acara terdekat dan tidak disimpan.' ?></p>

                        <label class="fl-radio">
                            <input type="radio" name="lokasi_mode" value="wilayah"<?= $lokasiMode === 'wilayah' ? ' checked' : '' ?>>
                            <span>Berdasarkan Wilayah</span>
                        </label>
                        <input type="search" class="input fl-search" placeholder="Cari wilayah" aria-label="Cari wilayah" data-fl-search="[data-fl-wilayah]">
                        <div class="fl-list">
                            <?php foreach ($wilayahList as $w): ?>
                                <label class="fl-row" data-fl-wilayah data-text="<?= htmlspecialchars(mb_strtolower((string) $w), ENT_QUOTES) ?>">
                                    <span><?= htmlspecialchars((string) $w) ?></span>
                                    <input type="checkbox" name="kota[]" value="<?= htmlspecialchars((string) $w, ENT_QUOTES) ?>"<?= $isKota((string) $w) ? ' checked' : '' ?>>
                                </label>
                            <?php endforeach; ?>
                            <?php if (!$wilayahList): ?><p class="fl-note">Belum ada wilayah acara yang tersedia.</p><?php endif; ?>
                        </div>
                    </section>

                    <!-- Tanggal -->
                    <section class="fl-panel" data-fl-panel="tanggal" role="tabpanel" hidden>
                        <h3 class="fl-panel-title">Tanggal</h3>
                        <?php foreach ($tanggalOptions as $val => $label): ?>
                            <label class="fl-radio">
                                <input type="radio" name="tanggal" value="<?= $val ?>"<?= $tanggal === $val ? ' checked' : '' ?>>
                                <span><?= $label ?></span>
                            </label>
                        <?php endforeach; ?>
                        <div class="fl-dates" data-fl-dates>
                            <label class="fl-date-field">Dari
                                <input type="date" class="input" name="tgl_dari" value="<?= htmlspecialchars($tglDariRaw, ENT_QUOTES) ?>">
                            </label>
                            <label class="fl-date-field">Sampai
                                <input type="date" class="input" name="tgl_sampai" value="<?= htmlspecialchars($tglSampaiRaw, ENT_QUOTES) ?>">
                            </label>
                        </div>
                    </section>

                    <!-- Waktu -->
                    <section class="fl-panel" data-fl-panel="waktu" role="tabpanel" hidden>
                        <h3 class="fl-panel-title">Waktu</h3>
                        <div class="fl-list">
                            <?php foreach ($waktuOptions as $val => $label): ?>
                                <label class="fl-row">
                                    <span><?= $label ?></span>
                                    <input type="checkbox" name="waktu[]" value="<?= $val ?>"<?= in_array($val, $waktuSel, true) ? ' checked' : '' ?>>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <p class="fl-note">Berdasarkan jam mulai acara.</p>
                    </section>

                    <!-- Harga -->
                    <section class="fl-panel" data-fl-panel="harga" role="tabpanel" hidden>
                        <h3 class="fl-panel-title">Harga</h3>
                        <?php foreach ($hargaOptions as $val => $label): ?>
                            <label class="fl-radio">
                                <input type="radio" name="harga" value="<?= $val ?>"<?= $harga === $val ? ' checked' : '' ?>>
                                <span><?= $label ?></span>
                            </label>
                        <?php endforeach; ?>
                        <p class="fl-note">Berdasarkan harga tiket termurah tiap acara.</p>
                    </section>
                </div>
            </div>
            <div class="fl-foot">
                <button type="button" class="fl-reset" data-fl-reset>Reset</button>
                <button type="submit" class="fl-apply">Terapkan</button>
            </div>
        </form>
    </div>
    <script src="<?= BASE_URL ?>/assets/default-banner.js"></script>
    <script src="<?= BASE_URL ?>/assets/event-marquee.js?v=<?= @filemtime(__DIR__ . '/../../assets/event-marquee.js') ?: time() ?>"></script>
    <script src="<?= BASE_URL ?>/assets/jelajah-filter.js?v=<?= @filemtime(__DIR__ . '/../../assets/jelajah-filter.js') ?: time() ?>"></script>
</body>

</html>