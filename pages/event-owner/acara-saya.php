<?php
declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once __DIR__ . '/event-layout.php';
require_once __DIR__ . '/../../api/helpers/EventMetricsHelper.php';
$db = ViewHelper::getDb();

$owner = ViewHelper::requireLogin(AuthHelper::ROLE_EVENT_OWNER);

$status = strtoupper(trim((string) ($_GET['status'] ?? 'SEMUA')));
$search = trim((string) ($_GET['search'] ?? ''));
$allowedStatuses = ['DRAF', 'MENUNGGU_TINJAUAN', 'DISETUJUI', 'TERBIT', 'PUBLISHED', 'DITOLAK', 'SELESAI', 'BATAL'];
if ($status !== 'SEMUA' && !in_array($status, $allowedStatuses, true)) {
    $status = 'SEMUA';
}
$perPage = 12;
$page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
$where = ['e.owner_id = :owner_id AND e.deleted_at IS NULL'];
$params = ['owner_id' => $owner['id']];
if ($status !== 'SEMUA') {
    $where[] = 'e.status_verifikasi = :status';
    $params['status'] = $status;
}
if ($search !== '') {
    $where[] = '(e.judul_event ILIKE :search_title OR e.nama_tempat ILIKE :search_place)';
    $pattern = '%' . addcslashes($search, '%_\\') . '%';
    $params['search_title'] = $pattern;
    $params['search_place'] = $pattern;
}
$whereSql = implode(' AND ', $where);
$countStmt = $db->prepare('SELECT COUNT(*) FROM events e WHERE ' . $whereSql);
$countStmt->execute($params);
$totalFiltered = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalFiltered / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$sql = "SELECT e.*, " . EventMetricsHelper::seatCountSql() . " AS total_pendaftar
    FROM events e
    WHERE {$whereSql}
    ORDER BY e.created_at DESC, e.id DESC
    LIMIT {$perPage} OFFSET {$offset}";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$events = $stmt->fetchAll();

// Hitung counts per status
$stmtCounts = $db->prepare("
    SELECT status_verifikasi, COUNT(*) as cnt 
    FROM events 
    WHERE owner_id = :owner_id AND deleted_at IS NULL 
    GROUP BY status_verifikasi
");
$stmtCounts->execute(['owner_id' => $owner['id']]);
$rawCounts = $stmtCounts->fetchAll(PDO::FETCH_KEY_PAIR);
$totalSemua = array_sum($rawCounts);
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta charset="utf-8">
    <meta name="csrf-token" content="<?= htmlspecialchars(AuthHelper::generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
    <title>TIXORA — Organizer — Acara Saya</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/event-owner/styles.css">
</head>

<body>
    <div class="frame">
        <div class="app">
            <?= EO::sidebar($db, $owner, 'acara-saya') ?>

            <main class="main">
                <p class="crumb">Acara saya</p>
                <div class="head">
                    <div>
                        <h1 class="page-title">Acara saya</h1>
                        <p class="page-subtitle">Pilih acara untuk mengelola tiket, rundown, peserta, RAB, panitia, dan analitik</p>
                    </div>
                    <div class="head-actions">
                        <a href="<?= BASE_URL ?>/event-owner/buat-acara" class="button primary-button button-large"
                            style="text-decoration:none">+ Buat acara</a>
                    </div>
                </div>

                <?php if (isset($_GET['draf'])): ?>
                    <div class="alert alert-success" style="margin-bottom:16px">Draf acara tersimpan. Lanjutkan kapan saja lewat tombol "Lanjutkan".</div>
                <?php elseif (isset($_GET['dihapus'])): ?>
                    <div class="alert alert-success" style="margin-bottom:16px">Draf acara berhasil dihapus.</div>
                <?php elseif (isset($_GET['diajukan'])): ?>
                    <div class="alert alert-info" style="margin-bottom:16px"><span>Acara berhasil diajukan dan kini berstatus <b>Menunggu tinjauan</b>. Admin akan memberi keputusan.</span></div>
                <?php endif; ?>

                <form method="GET" action="" class="filter-bar">
                    <?php if ($status !== 'SEMUA'): ?>
                        <input type="hidden" name="status" value="<?= htmlspecialchars($status) ?>">
                    <?php endif; ?>
                    <input type="text" name="search" class="input" style="flex:1;width:auto"
                        placeholder="Cari nama acara..." value="<?= htmlspecialchars($search) ?>">
                    <button type="submit" class="button secondary-button" style="cursor:pointer">Cari</button>
                </form>

                <div class="chip-row">
                    <a href="<?= BASE_URL ?>/event-owner/acara-saya"
                        class="chip <?= $status === 'SEMUA' ? 'chip-active' : '' ?>" style="text-decoration:none">
                        Semua <?= $totalSemua ?>
                    </a>
                    <a href="<?= BASE_URL ?>/event-owner/acara-saya?status=DRAF"
                        class="chip <?= $status === 'DRAF' ? 'chip-active' : '' ?>" style="text-decoration:none">
                        Draf <?= $rawCounts['DRAF'] ?? 0 ?>
                    </a>
                    <a href="<?= BASE_URL ?>/event-owner/acara-saya?status=MENUNGGU_TINJAUAN"
                        class="chip <?= $status === 'MENUNGGU_TINJAUAN' ? 'chip-active' : '' ?>"
                        style="text-decoration:none">
                        Menunggu <?= $rawCounts['MENUNGGU_TINJAUAN'] ?? 0 ?>
                    </a>
                    <a href="<?= BASE_URL ?>/event-owner/acara-saya?status=TERBIT"
                        class="chip <?= $status === 'TERBIT' ? 'chip-active' : '' ?>" style="text-decoration:none">
                        Terbit <?= ($rawCounts['TERBIT'] ?? 0) + ($rawCounts['PUBLISHED'] ?? 0) ?>
                    </a>
                    <a href="<?= BASE_URL ?>/event-owner/acara-saya?status=DITOLAK"
                        class="chip <?= $status === 'DITOLAK' ? 'chip-active' : '' ?>" style="text-decoration:none">
                        Ditolak <?= $rawCounts['DITOLAK'] ?? 0 ?>
                    </a>
                </div>

                <div class="tbl-card tbl-stack tbl-grid tbl-events">
                    <div class="tbl-head">
                        <div class="tbl-cell">ACARA</div>
                        <div class="tbl-cell">TANGGAL</div>
                        <div class="tbl-cell">PENDAFTAR</div>
                        <div class="tbl-cell">STATUS</div>
                        <div class="tbl-cell tbl-right">TINDAKAN</div>
                    </div>

                    <?php foreach ($events as $ev):
                        $terdaftar = (int) $ev['total_pendaftar'];
                        $kuota = max(0, (int) $ev['kuota']);
                        $persen = $kuota > 0 ? min(100, (int) round($terdaftar / $kuota * 100)) : 0;
                        $lokasi = trim(($ev['nama_tempat'] ?? '') . ', ' . ($ev['kota'] ?? ''), ', ');
                    ?>
                        <div class="tbl-row">
                            <div class="tbl-cell">
                                <a href="<?= EO::url('ringkasan', $ev['id']) ?>" class="ev-title" title="<?= EO::e($ev['judul_event']) ?>"><?= EO::e($ev['judul_event']) ?></a>
                                <div class="cell-sub" title="<?= EO::e($lokasi) ?>"><?= EO::e($lokasi) ?></div>
                            </div>
                            <div class="tbl-cell ev-date"><?= EO::e(EO::tanggal($ev['tanggal_mulai'])) ?></div>
                            <div class="tbl-cell">
                                <div class="ev-quota"><b><?= $terdaftar ?></b><span>/ <?= $kuota ?></span></div>
                                <div class="progress ev-quota-bar" title="<?= $persen ?>% kuota terisi"><div class="progress-fill" style="width:<?= $persen ?>%;background:#4f35e0;cursor:default"></div></div>
                            </div>
                            <div class="tbl-cell"><?= EO::badge(EO::eventBadge($ev['status_verifikasi'])) ?></div>
                            <div class="tbl-cell tbl-right">
                                <?php if (in_array($ev['status_verifikasi'], ['DRAF', 'DITOLAK'], true)): ?>
                                    <a href="<?= BASE_URL ?>/event-owner/buat-acara?id=<?= EO::e($ev['id']) ?>"
                                        class="button secondary-button small-button"
                                        style="text-decoration:none;cursor:pointer"><?= $ev['status_verifikasi'] === 'DRAF' ? 'Edit &amp; lanjutkan' : 'Perbaiki' ?></a>
                                <?php endif; ?>
                                <?php if (in_array($ev['status_verifikasi'], ['TERBIT', 'PUBLISHED'], true)): ?>
                                    <a href="<?= EO::url('scan-tiket', $ev['id']) ?>"
                                        class="button secondary-button small-button"
                                        style="text-decoration:none;cursor:pointer">Scan tiket</a>
                                <?php endif; ?>
                                <a href="<?= EO::url('ringkasan', $ev['id']) ?>" class="button primary-button small-button"
                                    style="text-decoration:none;cursor:pointer">Kelola</a>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <?php if (empty($events)): ?>
                        <div style="padding:48px 16px;text-align:center">
                            <p class="slate">Tidak ada acara yang sesuai filter saat ini.</p>
                            <a href="<?= BASE_URL ?>/event-owner/buat-acara" class="button primary-button small-button"
                                style="margin-top:12px;display:inline-flex;text-decoration:none">+ Buat acara baru</a>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if ($totalPages > 1): ?>
                    <nav aria-label="Navigasi acara saya" style="display:flex;justify-content:space-between;align-items:center;margin:14px 2px">
                        <span class="slate">Halaman <?= $page ?> dari <?= $totalPages ?> · <?= number_format($totalFiltered, 0, ',', '.') ?> acara</span>
                        <div style="display:flex;gap:8px">
                            <?php if ($page > 1): ?><a class="button secondary-button small-button" href="?<?= htmlspecialchars(http_build_query(array_filter(['status' => $status, 'search' => $search, 'page' => $page - 1], static fn($v) => $v !== '' && $v !== 'SEMUA'))) ?>">Sebelumnya</a><?php endif; ?>
                            <?php if ($page < $totalPages): ?><a class="button secondary-button small-button" href="?<?= htmlspecialchars(http_build_query(array_filter(['status' => $status, 'search' => $search, 'page' => $page + 1], static fn($v) => $v !== '' && $v !== 'SEMUA'))) ?>">Berikutnya</a><?php endif; ?>
                        </div>
                    </nav>
                <?php endif; ?>
            </main>
        </div>
    </div>
    <script>
        document.querySelectorAll('.js-ajukan').forEach((btn) => btn.addEventListener('click', async () => {
            const ok = await eoConfirm({
                title: 'Ajukan acara untuk ditinjau?',
                text: 'Acara akan berstatus Menunggu tinjauan dan tidak dapat diedit sampai admin memberi keputusan.',
                confirmLabel: 'Ya, ajukan'
            });
            if (!ok) return;
            btn.disabled = true;
            try {
                const res = await fetch('<?= BASE_URL ?>/api/owner/submit-event/' + btn.dataset.id, {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    headers: { 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.content || '' }
                });
                const json = await res.json().catch(() => ({}));
                if (res.ok && json.success !== false) { location.reload(); return; }
                alert(json.message || 'Gagal mengajukan acara.');
            } catch (e) { alert('Tidak dapat terhubung ke server.'); }
            btn.disabled = false;
        }));
    </script>
    <script src="<?= BASE_URL ?>/event-owner/sidebar.js"></script>
</body>

</html>