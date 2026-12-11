<?php

declare(strict_types=1);

require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once __DIR__ . '/../../api/helpers/BannerHelper.php';
$db = ViewHelper::getDb();
PaymentHelper::ensureSchema($db);

$currentUser = ViewHelper::requireLogin(AuthHelper::ROLE_USER);
PaymentHelper::expireOverdue($db);

$successMsg = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_ticket') {
    if (!ViewHelper::checkCsrf()) {
        $errorMsg = 'Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } else {
        try {
            $db->beginTransaction();
            // Urutan kunci: event -> payment -> ticket (sama dengan pembatalan acara).
            $eventLock = $db->prepare("SELECT e.id
                FROM events e JOIN tickets t ON t.event_id=e.id
                WHERE t.id=:id AND t.user_id=:uid AND e.deleted_at IS NULL AND t.deleted_at IS NULL FOR UPDATE OF e");
            $params = ['id' => $_POST['ticket_id'] ?? '', 'uid' => $currentUser['id']];
            $eventLock->execute($params);
            $ev = $eventLock->fetch();
            if (!$ev) { throw new DomainException('Tiket tidak ditemukan.'); }
            require_once __DIR__.'/../../api/helpers/AccountLifecycleHelper.php';
            AccountLifecycleHelper::lockActor($db,(string)$currentUser['id'],AuthHelper::ROLE_USER);
            $clock=$db->prepare('SELECT CASE WHEN tanggal_mulai>clock_timestamp()::timestamp THEN 1 ELSE 0 END FROM events WHERE id=:id');
            $clock->execute(['id'=>$ev['id']]);
            if ((int)$clock->fetchColumn() !== 1) { throw new DomainException('Tiket ini tidak dapat dibatalkan.'); }
            $pay = $db->prepare('SELECT id,status,CASE WHEN batas_waktu <= clock_timestamp()::timestamp THEN 1 ELSE 0 END AS lewat FROM payments WHERE ticket_id=:id FOR UPDATE');
            $pay->execute(['id' => $params['id']]);
            $payment = $pay->fetch();
            $ticket = $db->prepare('SELECT status_tiket,status_kehadiran FROM tickets WHERE id=:id AND user_id=:uid FOR UPDATE');
            $ticket->execute($params);
            $tk = $ticket->fetch();
            if (!$tk || !in_array($tk['status_tiket'], ['AKTIF','MENUNGGU_PEMBAYARAN'], true) || AuthHelper::isDatabaseBooleanTrue($tk['status_kehadiran'])) {
                throw new DomainException('Tiket ini tidak dapat dibatalkan.');
            }
            if ($tk['status_tiket'] === 'MENUNGGU_PEMBAYARAN') {
                if (!$payment || $payment['status'] !== 'MENUNGGU') {
                    throw new DomainException('Status pembayaran tidak konsisten. Hubungi administrator.');
                }
                $db->prepare("UPDATE payments SET status=:status WHERE id=:id AND status='MENUNGGU'")
                    ->execute(['status' => (int) $payment['lewat'] === 1 ? 'KEDALUWARSA' : 'DIBATALKAN', 'id' => $payment['id']]);
            }
            $db->prepare("UPDATE tickets SET status_tiket='BATAL' WHERE id=:id AND user_id=:uid")->execute($params);
            $db->commit();
            header('Location: ' . BASE_URL . '/tiket-saya?dibatalkan=1');
            exit;
        } catch (DomainException $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            $errorMsg = $e->getMessage();
        } catch (Throwable $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            error_log('[TIXORA] Pembatalan tiket gagal: SQLSTATE=' . $e->getCode());
            $errorMsg = 'Tiket tidak dapat dibatalkan saat ini. Silakan coba lagi.';
        }
    }
}
if (isset($_GET['dibatalkan'])) {
    $successMsg = 'Tiket berhasil dibatalkan.';
}


$now = date('Y-m-d H:i:s');
$countsStmt = $db->prepare("SELECT COUNT(*) AS semua,
        COUNT(*) FILTER (WHERE t.status_tiket = 'BATAL') AS cancelled,
        COUNT(*) FILTER (WHERE t.status_tiket <> 'BATAL' AND (t.status_kehadiran IS TRUE OR e.tanggal_mulai < :now_completed)) AS completed,
        COUNT(*) FILTER (WHERE t.status_tiket <> 'BATAL' AND t.status_kehadiran IS NOT TRUE AND e.tanggal_mulai >= :now_upcoming) AS upcoming
    FROM tickets t JOIN events e ON e.id = t.event_id
    WHERE t.user_id = :user_id");
$countsStmt->execute(['now_completed' => $now, 'now_upcoming' => $now, 'user_id' => $currentUser['id']]);
$countRow = $countsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$counts = [
    'all' => (int) ($countRow['semua'] ?? 0),
    'upcoming' => (int) ($countRow['upcoming'] ?? 0),
    'completed' => (int) ($countRow['completed'] ?? 0),
    'cancelled' => (int) ($countRow['cancelled'] ?? 0),
];
$filter = (string) ($_GET['filter'] ?? 'upcoming');
if (!array_key_exists($filter, $counts)) { $filter = 'upcoming'; }
$where = ['t.user_id = :user_id'];
$params = ['user_id' => $currentUser['id']];
if ($filter === 'cancelled') {
    $where[] = "t.status_tiket = 'BATAL'";
} elseif ($filter === 'completed') {
    $where[] = "t.status_tiket <> 'BATAL' AND (t.status_kehadiran IS TRUE OR e.tanggal_mulai < :now)";
    $params['now'] = $now;
} elseif ($filter === 'upcoming') {
    $where[] = "t.status_tiket <> 'BATAL' AND t.status_kehadiran IS NOT TRUE AND e.tanggal_mulai >= :now";
    $params['now'] = $now;
}
$perPage = 12;
$page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
$totalFiltered = $counts[$filter];
$totalPages = max(1, (int) ceil($totalFiltered / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;
$whereSql = implode(' AND ', $where);
$stmt = $db->prepare("SELECT t.*, e.judul_event, e.kategori, e.banner_url, e.tanggal_mulai, e.tanggal_selesai, e.nama_tempat, e.kota,
        p.order_id AS order_menunggu
    FROM tickets t
    JOIN events e ON t.event_id = e.id
    LEFT JOIN LATERAL (
        SELECT order_id FROM payments p
        WHERE p.ticket_id = t.id AND p.status = 'MENUNGGU'
        ORDER BY p.created_at DESC, p.id DESC LIMIT 1
    ) p ON TRUE
    WHERE {$whereSql}
    ORDER BY t.created_at DESC, t.id DESC
    LIMIT {$perPage} OFFSET {$offset}");
$stmt->execute($params);
$allTickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

$upcoming = [];
$completed = [];
$cancelled = [];
foreach ($allTickets as $ticket) {
    if ($ticket['status_tiket'] === 'BATAL') {
        $cancelled[] = $ticket;
    } elseif (AuthHelper::isDatabaseBooleanTrue($ticket['status_kehadiran'] ?? false) || $ticket['tanggal_mulai'] < $now) {
        $completed[] = $ticket;
    } else {
        $upcoming[] = $ticket;
    }
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TIXORA — Tiket Saya</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/user/styles.css">
</head>

<body>
    <div class="frame tx-style-1f688caae9 frame-sticky">
        <?php ViewHelper::renderNavbar('tiket'); ?>

        <main class="tx-style-7aca552fb6">
            <h1 class="page-title tx-style-49f14f8f83">Tiket Saya</h1>

            <div class="tabs">
                <a class="tab<?= $filter === 'upcoming' ? ' tab-active' : '' ?>" href="?filter=upcoming">Akan datang (<?= $counts['upcoming'] ?>)</a>
                <a class="tab<?= $filter === 'completed' ? ' tab-active' : '' ?>" href="?filter=completed">Selesai (<?= $counts['completed'] ?>)</a>
                <a class="tab<?= $filter === 'cancelled' ? ' tab-active' : '' ?>" href="?filter=cancelled">Dibatalkan (<?= $counts['cancelled'] ?>)</a>
                <a class="tab<?= $filter === 'all' ? ' tab-active' : '' ?>" href="?filter=all">Semua (<?= $counts['all'] ?>)</a>
            </div>

            <?php if (in_array($filter, ['all', 'upcoming'], true)): ?>
            <div id="sec-upcoming">
                <?php if (!empty($upcoming)): ?>
                    <?php foreach ($upcoming as $t): ?>
                        <div class="ticket-row">
                            <div style="flex:none">
                                <?= BannerHelper::render($t, 'thumb') ?>
                            </div>
                            <div class="ticket-row-body">
                                <?php if ($t['status_tiket'] === 'MENUNGGU_PEMBAYARAN'): ?>
                                    <span class="badge badge-warning"><span class="badge-dot"></span>Menunggu pembayaran</span>
                                <?php else: ?>
                                    <span class="badge badge-success"><span class="badge-dot"></span>Sah / Aktif</span>
                                <?php endif; ?>
                                <h3 class="ticket-row-title"><?= htmlspecialchars($t['judul_event']) ?></h3>
                                <p class="ticket-row-meta"><?= date('d M Y', strtotime($t['tanggal_mulai'])) ?> ·
                                    <?= htmlspecialchars($t['kode_tiket']) ?> · Kategori:
                                    <?= htmlspecialchars($t['jenis_tiket']) ?>
                                </p>
                            </div>
                            <div style="display:flex;gap:12px;align-items:center">
                                <form method="POST" action="" style="margin:0" onsubmit="return confirm('Batalkan tiket ini?')">
                                    <?= ViewHelper::csrfField() ?>
                                    <input type="hidden" name="action" value="cancel_ticket">
                                    <input type="hidden" name="ticket_id" value="<?= htmlspecialchars($t['id']) ?>">
                                    <button type="submit" class="button danger-button" style="cursor:pointer">Batal</button>
                                </form>

                                <?php if ($t['status_tiket'] === 'MENUNGGU_PEMBAYARAN' && !empty($t['order_menunggu'])): ?>
                                    <a href="<?= BASE_URL ?>/pembayaran?order=<?= urlencode($t['order_menunggu']) ?>"
                                        class="button primary-button" style="text-decoration:none">Bayar</a>
                                <?php else: ?>
                                    <a href="<?= BASE_URL ?>/tiket-digital?id=<?= $t['id'] ?>" class="button primary-button"
                                        style="text-decoration:none">Buka Tiket</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div
                        style="padding:32px 16px;text-align:center;background:#fff;border-radius:12px;border:1px solid #E4E4EE;margin-bottom:20px">
                        <p class="slate">Belum ada tiket aktif untuk acara mendatang.</p>
                        <a href="<?= BASE_URL ?>/jelajah-acara" class="button secondary-button"
                            style="margin-top:12px;display:inline-flex">Cari Acara Menarik</a>
                    </div>
                <?php endif; ?>
            </div>

            <?php endif; ?>
            <?php if (in_array($filter, ['all', 'completed'], true)): ?>
            <div id="sec-completed">
                <h2 class="group-label">SELESAI</h2>
                <?php if (!empty($completed)): ?>
                    <?php foreach ($completed as $t): ?>
                        <div class="ticket-row">
                            <div class="is-dimmed" style="flex:none">
                                <?= BannerHelper::render($t, 'thumb') ?>
                            </div>
                            <div class="ticket-row-body">
                                <span class="badge badge-neutral"><span
                                        class="badge-dot"></span><?= AuthHelper::isDatabaseBooleanTrue($t['status_kehadiran'] ?? false) ? 'Sudah Digunakan' : 'Selesai' ?></span>
                                <h3 class="ticket-row-title"><?= htmlspecialchars($t['judul_event']) ?></h3>
                                <p class="ticket-row-meta"><?= date('d M Y', strtotime($t['tanggal_mulai'])) ?> ·
                                    <?= htmlspecialchars($t['kode_tiket']) ?>
                                </p>
                            </div>
                            <a href="<?= BASE_URL ?>/tiket-digital?id=<?= $t['id'] ?>" class="button ghost-button"
                                style="text-decoration:none">Detail</a>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="slate" style="padding:16px 0">Tidak ada riwayat acara yang selesai.</p>
                <?php endif; ?>
            </div>

            <?php endif; ?>
            <?php if (in_array($filter, ['all', 'cancelled'], true)): ?>
            <div id="sec-cancelled">
                <h2 class="group-label">DIBATALKAN</h2>
                <?php if (!empty($cancelled)): ?>
                    <?php foreach ($cancelled as $t): ?>
                        <div class="ticket-row">
                            <div class="is-dimmed" style="flex:none">
                                <?= BannerHelper::render($t, 'thumb') ?>
                            </div>
                            <div class="ticket-row-body">
                                <span class="badge badge-error"><span class="badge-dot"></span>Dibatalkan</span>
                                <h3 class="ticket-row-title"><?= htmlspecialchars($t['judul_event']) ?></h3>
                                <p class="ticket-row-meta"><?= htmlspecialchars($t['kode_tiket']) ?></p>
                            </div>
                            <a href="<?= BASE_URL ?>/tiket-digital?id=<?= $t['id'] ?>" class="button ghost-button"
                                style="text-decoration:none">Detail</a>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="slate" style="padding:16px 0">Tidak ada tiket yang dibatalkan.</p>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($totalPages > 1): ?>
                <nav aria-label="Navigasi tiket saya" style="display:flex;justify-content:space-between;align-items:center;margin:16px 0">
                    <span class="slate">Halaman <?= $page ?> dari <?= $totalPages ?> · <?= $totalFiltered ?> tiket</span>
                    <div style="display:flex;gap:8px">
                        <?php if ($page > 1): ?><a class="button secondary-button" href="?<?= htmlspecialchars(http_build_query(['filter' => $filter, 'page' => $page - 1])) ?>">Sebelumnya</a><?php endif; ?>
                        <?php if ($page < $totalPages): ?><a class="button secondary-button" href="?<?= htmlspecialchars(http_build_query(['filter' => $filter, 'page' => $page + 1])) ?>">Berikutnya</a><?php endif; ?>
                    </div>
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