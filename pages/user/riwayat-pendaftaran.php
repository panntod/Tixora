<?php
declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
$db = ViewHelper::getDb();
PaymentHelper::ensureSchema($db);
PaymentHelper::expireOverdue($db);

$currentUser = ViewHelper::requireLogin(AuthHelper::ROLE_USER);

$now = date('Y-m-d H:i:s');
$statsStmt = $db->prepare("SELECT COUNT(*) AS semua,
        COUNT(*) FILTER (WHERE t.status_tiket = 'BATAL') AS batal,
        COUNT(*) FILTER (WHERE t.status_tiket <> 'BATAL' AND (t.status_kehadiran IS TRUE OR e.tanggal_mulai < :now_selesai)) AS selesai,
        COUNT(*) FILTER (WHERE t.status_tiket <> 'BATAL' AND t.status_kehadiran IS NOT TRUE AND e.tanggal_mulai >= :now_akan) AS akan
    FROM tickets t JOIN events e ON e.id = t.event_id
    WHERE t.user_id = :uid");
$statsStmt->execute(['now_selesai' => $now, 'now_akan' => $now, 'uid' => $currentUser['id']]);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$counts = [
    'semua' => (int) ($stats['semua'] ?? 0),
    'akan' => (int) ($stats['akan'] ?? 0),
    'selesai' => (int) ($stats['selesai'] ?? 0),
    'batal' => (int) ($stats['batal'] ?? 0),
];

$filter = (string) ($_GET['filter'] ?? 'semua');
if (!array_key_exists($filter, $counts)) {
    $filter = 'semua';
}
$where = ['t.user_id = :uid'];
$params = ['uid' => $currentUser['id']];
if ($filter === 'batal') {
    $where[] = "t.status_tiket = 'BATAL'";
} elseif ($filter === 'selesai') {
    $where[] = "t.status_tiket <> 'BATAL' AND (t.status_kehadiran IS TRUE OR e.tanggal_mulai < :now)";
    $params['now'] = $now;
} elseif ($filter === 'akan') {
    $where[] = "t.status_tiket <> 'BATAL' AND t.status_kehadiran IS NOT TRUE AND e.tanggal_mulai >= :now";
    $params['now'] = $now;
}
$whereSql = implode(' AND ', $where);
$perPage = 20;
$page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
$totalFiltered = $counts[$filter];
$totalPages = max(1, (int) ceil($totalFiltered / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = $db->prepare("SELECT t.id, t.kode_tiket, t.status_tiket, t.status_kehadiran, t.created_at,
           e.judul_event, e.tanggal_mulai,
           p.order_id, p.jumlah, p.status AS status_bayar
    FROM tickets t
    JOIN events e ON e.id = t.event_id
    LEFT JOIN LATERAL (
        SELECT order_id, jumlah, status FROM payments
        WHERE ticket_id = t.id ORDER BY created_at DESC, id DESC LIMIT 1
    ) p ON TRUE
    WHERE {$whereSql}
    ORDER BY t.created_at DESC, t.id DESC
    LIMIT {$perPage} OFFSET {$offset}");
$stmt->execute($params);
$shown = $stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($shown as &$row) {
    if ($row['status_tiket'] === 'BATAL') {
        $row['grup'] = 'batal';
    } elseif (AuthHelper::isDatabaseBooleanTrue($row['status_kehadiran'] ?? false) || $row['tanggal_mulai'] < $now) {
        $row['grup'] = 'selesai';
    } else {
        $row['grup'] = 'akan';
    }
}
unset($row);

$chip = fn(string $key, string $label) => '<a href="' . BASE_URL . '/riwayat-pendaftaran?filter=' . $key . '" class="chip '
    . ($filter === $key ? 'chip-active' : '') . '" style="text-decoration:none">' . $label . ' ' . $counts[$key] . '</a>';
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — Riwayat Pendaftaran</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/user/styles.css">
</head>

<body>
    <div class="frame tx-style-5bc8079a41">
        <?php ViewHelper::renderNavbar('tiket'); ?>
        <main class="page-body tx-style-e5d5285078">
            <h1 class="page-title tx-style-8677744d08">Akun saya</h1>
            <div class="two-col">
                <nav class="side-nav stack tx-style-d767683936"><a class="side-link" href="<?= BASE_URL ?>/akun" style="text-decoration:none">Profil</a><a
                        class="side-link side-link-active" href="<?= BASE_URL ?>/riwayat-pendaftaran" style="text-decoration:none">Riwayat pendaftaran</a></nav>
                <div class="tx-style-88e7a5ed79">
                    <div class="chip-row"><?= $chip('semua', 'Semua') ?><?= $chip('akan', 'Akan datang') ?><?= $chip('selesai', 'Selesai') ?><?= $chip('batal', 'Dibatalkan') ?></div>
                    <div class="tbl-card">
                        <div class="tbl-head">
                            <div class="tbl-cell tx-style-667fedd0e8">ACARA</div>
                            <div class="tbl-cell tx-style-c6fffdfe96">NO. PESANAN</div>
                            <div class="tbl-cell tx-style-db4cf10b18">TANGGAL</div>
                            <div class="tbl-cell tx-style-581be415aa">TOTAL</div>
                            <div class="tbl-cell tx-style-d52ddd0894">STATUS</div>
                            <div class="tbl-cell tx-style-624b33c36d"></div>
                        </div>
                        <?php if (empty($shown)): ?>
                            <div class="tbl-row"><div class="tbl-cell">Belum ada pendaftaran.</div></div>
                        <?php endif; ?>
                        <?php foreach ($shown as $r): ?>
                            <?php
                                $pending = $r['status_tiket'] === 'MENUNGGU_PEMBAYARAN';
                                if ($r['grup'] === 'batal') {
                                    $badge = ['badge-error', $r['status_bayar'] === 'KEDALUWARSA' ? 'Kedaluwarsa' : 'Dibatalkan'];
                                } elseif ($pending) {
                                    $badge = ['badge-warning', 'Menunggu pembayaran'];
                                } elseif (AuthHelper::isDatabaseBooleanTrue($r['status_kehadiran'] ?? false)) {
                                    $badge = ['badge-neutral', 'Sudah dipakai'];
                                } elseif ($r['grup'] === 'selesai') {
                                    $badge = ['badge-neutral', 'Selesai'];
                                } else {
                                    $badge = ['badge-success', 'Sah'];
                                }
                            ?>
                            <div class="tbl-row">
                                <div class="tbl-cell tx-style-667fedd0e8"><b><?= htmlspecialchars($r['judul_event']) ?></b></div>
                                <div class="tbl-cell tx-style-c6fffdfe96"><?= htmlspecialchars($r['order_id'] ?? $r['kode_tiket']) ?></div>
                                <div class="tbl-cell tx-style-db4cf10b18"><?= date('d M Y', strtotime($r['tanggal_mulai'])) ?></div>
                                <div class="tbl-cell tx-style-581be415aa"><?= $r['jumlah'] !== null ? PaymentHelper::rupiah($r['jumlah']) : 'Gratis' ?></div>
                                <div class="tbl-cell tx-style-d52ddd0894"><span class="badge <?= $badge[0] ?>"><span class="badge-dot"></span><?= $badge[1] ?></span></div>
                                <div class="tbl-cell tbl-right tx-style-624b33c36d">
                                    <?php if ($pending && $r['status_bayar'] === 'MENUNGGU'): ?>
                                        <a href="<?= BASE_URL ?>/pembayaran?order=<?= urlencode($r['order_id']) ?>" class="button secondary-button small-button" style="text-decoration:none">Bayar</a>
                                    <?php else: ?>
                                        <a href="<?= BASE_URL ?>/tiket-digital?id=<?= htmlspecialchars($r['id']) ?>" class="button <?= $r['grup'] === 'akan' ? 'secondary-button' : 'ghost-button' ?> small-button" style="text-decoration:none"><?= $r['grup'] === 'akan' ? 'Lihat tiket' : 'Detail' ?></a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="row-between tx-style-c3f00cfc4e"><span><?= count($shown) ?> ditampilkan dari <?= $totalFiltered ?> pendaftaran pada filter ini</span></div>
                    <?php if ($totalPages > 1): ?>
                        <nav aria-label="Navigasi riwayat pendaftaran" style="display:flex;justify-content:space-between;align-items:center;margin:14px 2px">
                            <span class="slate">Halaman <?= $page ?> dari <?= $totalPages ?></span>
                            <div style="display:flex;gap:8px">
                                <?php if ($page > 1): ?><a class="button secondary-button small-button" href="?<?= htmlspecialchars(http_build_query(['filter' => $filter, 'page' => $page - 1])) ?>">Sebelumnya</a><?php endif; ?>
                                <?php if ($page < $totalPages): ?><a class="button secondary-button small-button" href="?<?= htmlspecialchars(http_build_query(['filter' => $filter, 'page' => $page + 1])) ?>">Berikutnya</a><?php endif; ?>
                            </div>
                        </nav>
                    <?php endif; ?>
                </div>
            </div>
        </main>
        <?php ViewHelper::renderFooter(); ?>
    </div>
</body>

</html>