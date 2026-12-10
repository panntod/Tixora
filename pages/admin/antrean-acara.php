<?php
declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
$db = ViewHelper::getDb();

$admin = ViewHelper::requireLogin(AuthHelper::ROLE_ADMIN);
$activePage = 'antrean';

$status = trim($_GET['status'] ?? 'MENUNGGU_TINJAUAN');
$search = trim($_GET['search'] ?? '');

$where = [];
$params = [];
if (!empty($status) && strtoupper($status) !== 'SEMUA') {
    $where[] = 'e.status_verifikasi = :status';
    $params['status'] = strtoupper($status);
}
if ($search !== '') {
    $where[] = '(e.judul_event ILIKE :search_title OR u.nama ILIKE :search_owner OR e.nama_tempat ILIKE :search_place)';
    $pattern = '%' . addcslashes($search, '%_\\') . '%';
    $params['search_title'] = $pattern; $params['search_owner'] = $pattern; $params['search_place'] = $pattern;
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$perPage = 25;
$page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
$count = $db->prepare('SELECT COUNT(*) FROM events e JOIN users u ON e.owner_id = u.id' . $whereSql);
$count->execute($params);
$totalFiltered = (int) $count->fetchColumn();
$totalPages = max(1, (int) ceil($totalFiltered / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$sql = "SELECT e.*, COALESCE(NULLIF(e.nama_penyelenggara, ''), u.nama) AS owner_nama, u.email AS owner_email,
               COALESCE(tc.total_pendaftar, 0) AS total_pendaftar
        FROM events e JOIN users u ON e.owner_id = u.id
        LEFT JOIN (SELECT event_id, COUNT(*) AS total_pendaftar FROM tickets
                   WHERE status_tiket <> 'BATAL' GROUP BY event_id) tc ON tc.event_id = e.id
        {$whereSql}
        ORDER BY e.created_at ASC, e.id ASC LIMIT {$perPage} OFFSET {$offset}";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$events = $stmt->fetchAll();

// Counts
$rawCounts = $db->query("SELECT status_verifikasi, COUNT(*) as cnt FROM events GROUP BY status_verifikasi")->fetchAll(PDO::FETCH_KEY_PAIR);
$totalSemua = array_sum($rawCounts);
$menungguCount = $rawCounts['MENUNGGU_TINJAUAN'] ?? 0;
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <title>TIXORA — Admin — Antrean Acara</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/admin/styles.css">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <script src="<?= BASE_URL ?>/admin/responsive.js" defer></script>
</head>

<body>
    <div class="frame" style="width:1440px;min-height:900px;height:auto">
        <div class="app">
            <?php include __DIR__ . '/_sidebar.php'; ?>

            <main class="main">
                <p class="crumb">Antrean acara</p>
                <div class="head">
                    <div>
                        <h1 class="page-title">Antrean Acara</h1>
                        <p class="page-subtitle">Tinjau pengajuan dan moderasi acara sebelum terbit</p>
                        <a href="<?= BASE_URL ?>/admin/pengajuan-lokasi" class="button secondary-button" style="text-decoration:none;margin-top:12px">Tinjau perubahan lokasi</a>
                    </div>
                </div>

                <form method="GET" action="" class="filter-bar">
                    <?php if ($status !== 'MENUNGGU_TINJAUAN'): ?>
                        <input type="hidden" name="status" value="<?= htmlspecialchars($status) ?>">
                    <?php endif; ?>
                    <input type="text" name="search" class="input" style="flex:1;width:auto" placeholder="Cari nama acara atau penyelenggara..." value="<?= htmlspecialchars($search) ?>">
                    <button type="submit" class="button secondary-button">Cari</button>
                </form>

                <div class="chip-row">
                    <a href="<?= BASE_URL ?>/admin/antrean-acara?status=MENUNGGU_TINJAUAN" class="chip <?= $status === 'MENUNGGU_TINJAUAN' ? 'chip-active' : '' ?>" style="text-decoration:none">
                        Menunggu Tinjauan <?= $rawCounts['MENUNGGU_TINJAUAN'] ?? 0 ?>
                    </a>
                    <a href="<?= BASE_URL ?>/admin/antrean-acara?status=TERBIT" class="chip <?= $status === 'TERBIT' ? 'chip-active' : '' ?>" style="text-decoration:none">
                        Terbit <?= ($rawCounts['TERBIT'] ?? 0) + ($rawCounts['PUBLISHED'] ?? 0) ?>
                    </a>
                    <a href="<?= BASE_URL ?>/admin/antrean-acara?status=DITOLAK" class="chip <?= $status === 'DITOLAK' ? 'chip-active' : '' ?>" style="text-decoration:none">
                        Ditolak <?= $rawCounts['DITOLAK'] ?? 0 ?>
                    </a>
                    <a href="<?= BASE_URL ?>/admin/antrean-acara?status=SEMUA" class="chip <?= $status === 'SEMUA' ? 'chip-active' : '' ?>" style="text-decoration:none">
                        Semua <?= $totalSemua ?>
                    </a>
                </div>

                <div class="tbl-card">
                    <div class="tbl-head">
                        <div class="tbl-cell" style="width:340px">ACARA</div>
                        <div class="tbl-cell" style="width:180px">PENYELENGGARA</div>
                        <div class="tbl-cell" style="width:120px">TANGGAL</div>
                        <div class="tbl-cell" style="width:150px">STATUS</div>
                        <div class="tbl-cell tbl-right" style="width:170px">TINDAKAN</div>
                    </div>

                    <?php if (!empty($events)): ?>
                        <?php foreach ($events as $ev): ?>
                            <div class="tbl-row">
                                <div class="tbl-cell" style="width:340px">
                                    <b><?= htmlspecialchars($ev['judul_event']) ?></b>
                                    <div class="cell-sub"><?= htmlspecialchars($ev['kategori']) ?> · <?= htmlspecialchars($ev['nama_tempat']) ?></div>
                                </div>
                                <div class="tbl-cell" style="width:180px">
                                    <b><?= htmlspecialchars($ev['owner_nama']) ?></b>
                                    <div class="cell-sub"><?= htmlspecialchars($ev['owner_email']) ?></div>
                                </div>
                                <div class="tbl-cell" style="width:120px">
                                    <?= date('d M Y', strtotime($ev['tanggal_mulai'])) ?>
                                </div>
                                <div class="tbl-cell" style="width:150px">
                                    <span class="badge <?= $ev['status_verifikasi'] === 'TERBIT' ? 'badge-success' : ($ev['status_verifikasi'] === 'MENUNGGU_TINJAUAN' ? 'badge-warning' : ($ev['status_verifikasi'] === 'DITOLAK' ? 'badge-error' : 'badge-neutral')) ?>">
                                        <span class="badge-dot"></span><?= htmlspecialchars($ev['status_verifikasi']) ?>
                                    </span>
                                </div>
                                <div class="tbl-cell tbl-right" style="width:170px">
                                    <a href="<?= BASE_URL ?>/admin/tinjauan-acara?id=<?= $ev['id'] ?>" class="button primary-button small-button" style="text-decoration:none">Tinjau</a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div style="padding:48px 16px;text-align:center">
                            <p class="slate">Tidak ada antrean acara pada status ini.</p>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if ($totalPages > 1): ?>
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-top:14px">
                        <span class="slate"><?= number_format($totalFiltered, 0, ',', '.') ?> hasil · Halaman <?= $page ?> dari <?= $totalPages ?></span>
                        <div style="display:flex;gap:8px">
                            <?php if ($page > 1): ?><a class="button secondary-button small-button" href="?<?= htmlspecialchars(http_build_query(array_filter(['status'=>$status,'search'=>$search,'page'=>$page-1]))) ?>">Sebelumnya</a><?php endif; ?>
                            <?php if ($page < $totalPages): ?><a class="button secondary-button small-button" href="?<?= htmlspecialchars(http_build_query(array_filter(['status'=>$status,'search'=>$search,'page'=>$page+1]))) ?>">Berikutnya</a><?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </main>
        </div>
    </div>
</body>

</html>