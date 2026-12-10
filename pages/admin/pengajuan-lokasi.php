<?php
declare(strict_types=1);
require_once __DIR__ . '/../../api/helpers/ViewHelper.php';
require_once __DIR__ . '/../../api/helpers/EventLocationHelper.php';
require_once __DIR__ . '/_helpers.php';
$db=ViewHelper::getDb();
$admin=ViewHelper::requireLogin(AuthHelper::ROLE_ADMIN);
header('Cache-Control: no-store');
$activePage='lokasi';
$menungguCount=(int)$db->query("SELECT count(*) FROM events WHERE status_verifikasi='MENUNGGU_TINJAUAN' AND deleted_at IS NULL")->fetchColumn();
$error=''; $success=isset($_GET['processed'])?'Keputusan perubahan lokasi tersimpan.':'';
$ready=EventLocationHelper::ready($db);
$status=is_string($_GET['status'] ?? null)?$_GET['status']:'MENUNGGU';
if (!in_array($status,['MENUNGGU','DISETUJUI','DITOLAK','DITARIK','SEMUA'],true)) { $status='MENUNGGU'; }
$requestFilter=EventLocationHelper::uuid($_GET['request_id'] ?? null)?$_GET['request_id']:null;
$page=max(1,min(100000,(int)($_GET['page'] ?? 1)));
$rows=[]; $total=0; $pages=1;
try { EventLocationHelper::checkActor($db,$admin['id'],AuthHelper::ROLE_ADMIN,false); }
catch (DomainException $e) { http_response_code(403); exit('Akses ditolak.'); }
try {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!AuthHelper::verifyCsrfRequest()) { throw new DomainException('Sesi formulir kedaluwarsa. Muat ulang halaman.'); }
        if (array_diff(array_keys($_POST),['csrf_token','request_id','decision','decision_note'])) { throw new DomainException('Data peninjauan tidak valid.'); }
        $decision=$_POST['decision'] ?? '';
        if (!is_string($decision) || !in_array($decision,['DISETUJUI','DITOLAK'],true)) { throw new DomainException('Keputusan tidak valid.'); }
        EventLocationHelper::decide($db,is_string($_POST['request_id'] ?? null)?$_POST['request_id']:'',$admin['id'],AuthHelper::ROLE_ADMIN,$decision,$_POST['decision_note'] ?? null);
        header('Location: '.BASE_URL.'/admin/pengajuan-lokasi?processed=1'); exit;
    }
} catch (DomainException $e) { $error=$e->getMessage(); }
catch (Throwable $e) { AppLogger::error('location','admin_decision',$e); $error='Keputusan gagal disimpan. Muat ulang halaman dan coba lagi.'; }
if ($ready) {
    $params=[]; $where=[];
    if ($requestFilter!==null) { $where[]='r.id=:request'; $params['request']=$requestFilter; }
    elseif ($status!=='SEMUA') { $where[]='r.status=:status'; $params['status']=$status; }
    $whereSql=$where?' WHERE '.implode(' AND ',$where):'';
    $stmt=$db->prepare('SELECT count(*) FROM event_location_requests r'.$whereSql); $stmt->execute($params); $total=(int)$stmt->fetchColumn();
    $pages=max(1,(int)ceil($total/15)); $page=min($page,$pages); $offset=($page-1)*15;
    $stmt=$db->prepare("SELECT r.*,e.judul_event,e.status_verifikasi,e.location_revision,e.owner_id AS current_owner,e.deleted_at,e.tanggal_mulai,
        e.nama_tempat,e.kota,ST_Y(e.location::geometry) AS latitude,ST_X(e.location::geometry) AS longitude,u.nama AS owner_name,a.nama AS reviewer_name,
        CASE WHEN e.tanggal_mulai<=clock_timestamp()::timestamp THEN 1 ELSE 0 END AS started,
        CASE WHEN EXISTS(SELECT 1 FROM ticket_checkin_logs l WHERE l.event_id=e.id) OR EXISTS(SELECT 1 FROM tickets t WHERE t.event_id=e.id AND (t.status_tiket='SUDAH_PAKAI' OR t.status_kehadiran IS TRUE)) THEN 1 ELSE 0 END AS checked_in
        FROM event_location_requests r JOIN events e ON e.id=r.event_id JOIN users u ON u.id=r.owner_id LEFT JOIN users a ON a.id=r.resolved_by
        {$whereSql} ORDER BY r.requested_at DESC,r.id DESC LIMIT 15 OFFSET {$offset}");
    $stmt->execute($params); $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>TIXORA — Pengajuan Lokasi</title><link rel="stylesheet" href="<?= BASE_URL ?>/admin/styles.css">
<script src="<?= BASE_URL ?>/admin/responsive.js" defer></script>
<script src="<?= BASE_URL ?>/assets/location-forms.js" defer></script>
</head><body>
<div class="frame" style="width:1440px;min-height:900px;height:auto"><div class="app">
<?php include __DIR__ . '/_sidebar.php'; ?>
<main class="main">
    <p class="crumb">Antrean acara / Pengajuan lokasi</p>
    <div class="head"><div><h1 class="page-title">Pengajuan perubahan lokasi</h1><p class="page-subtitle">Tinjau lokasi baru tanpa mengubah status acara, tiket, atau pembayaran.</p></div></div>
    <?php if ($error): ?><div class="alert alert-error" role="alert"><?= adm_h($error) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="alert alert-success" role="status"><?= adm_h($success) ?></div><?php endif; ?>
    <?php if (!$ready): ?><div class="alert alert-warning">Migration 022 belum diterapkan.</div><?php else: ?>
    <div class="chip-row" style="flex-wrap:wrap">
        <?php foreach (['MENUNGGU','DISETUJUI','DITOLAK','DITARIK','SEMUA'] as $filter): ?>
        <a class="chip <?= !$requestFilter && $status===$filter?'chip-active':'' ?>" href="<?= BASE_URL ?>/admin/pengajuan-lokasi?status=<?= adm_h($filter) ?>" style="text-decoration:none"><?= adm_h(ucfirst(strtolower($filter))) ?></a>
        <?php endforeach; ?>
    </div>
    <p><?= $total ?> pengajuan</p>
    <?php if (!$rows): ?><div class="card">Tidak ada pengajuan pada filter ini.</div><?php endif; ?>
    <div class="stack" style="gap:16px">
    <?php foreach ($rows as $row):
        $current=$row; $current['owner_id']=$row['current_owner'];
        $why=EventLocationHelper::approvalBlocked($current,$row);
    ?>
        <article class="card stack" style="gap:12px;overflow-wrap:anywhere">
            <h2 class="card-title"><?= adm_h($row['judul_event']) ?></h2>
            <p><?= adm_h($row['owner_name']) ?> · <?= adm_h(adm_status_label($row['status_verifikasi'])) ?> · <b><?= adm_h($row['status']) ?></b></p>
            <p class="card-sub-line">Diajukan <?= adm_h(adm_tgl_jam($row['requested_at'])) ?> · ID <?= adm_h($row['id']) ?></p>
            <div class="two-fields">
                <?php foreach (['old'=>'Lokasi sebelum pengajuan','new'=>'Lokasi yang diajukan'] as $prefix=>$label): ?>
                <div class="card" style="min-width:0"><b><?= adm_h($label) ?></b>
                    <p><?= adm_h($row[$prefix.'_venue']) ?>, <?= adm_h($row[$prefix.'_city']) ?></p>
                    <?php if ($row[$prefix.'_lat']!==null): ?>
                        <p>Lat <?= adm_h($row[$prefix.'_lat']) ?> · Lon <?= adm_h($row[$prefix.'_lng']) ?></p>
                        <a href="https://www.google.com/maps/search/?api=1&amp;query=<?= rawurlencode($row[$prefix.'_lat'].','.$row[$prefix.'_lng']) ?>" target="_blank" rel="noopener noreferrer">Lihat titik peta</a>
                    <?php else: ?><p>Belum ada koordinat.</p><?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <p><b>Lokasi resmi saat ini:</b> <?= adm_h($row['nama_tempat'].', '.$row['kota']) ?><?= $row['latitude']!==null?' · '.adm_h($row['latitude'].', '.$row['longitude']):'' ?></p>
            <p><b>Alasan perubahan:</b> <?= adm_h($row['reason']) ?></p>
            <?php if ($row['status']==='MENUNGGU'): ?>
                <?php if ($why): ?><div class="alert alert-warning"><?= adm_h($why) ?> Persetujuan tidak tersedia; pengajuan masih bisa ditolak.</div><?php else: ?>
                    <form method="POST" data-location-submit>
                        <?= ViewHelper::csrfField() ?><input type="hidden" name="request_id" value="<?= adm_h($row['id']) ?>"><input type="hidden" name="decision" value="DISETUJUI">
                        <button type="submit" class="button primary-button">Setujui dan perbarui lokasi</button>
                    </form>
                <?php endif; ?>
                <form method="POST" class="stack" style="gap:8px" data-location-submit>
                    <?= ViewHelper::csrfField() ?><input type="hidden" name="request_id" value="<?= adm_h($row['id']) ?>"><input type="hidden" name="decision" value="DITOLAK">
                    <label for="note-<?= adm_h($row['id']) ?>">Alasan penolakan</label>
                    <textarea id="note-<?= adm_h($row['id']) ?>" name="decision_note" class="input input-area" required maxlength="1000" rows="3"></textarea>
                    <button type="submit" class="button danger-outline-button">Tolak perubahan lokasi</button>
                </form>
            <?php else: ?>
                <p>Diproses oleh <?= adm_h($row['reviewer_name'] ?? '—') ?> pada <?= adm_h(adm_tgl_jam($row['resolved_at'])) ?>.</p>
                <?php if ($row['decision_note']): ?><p><b>Catatan:</b> <?= adm_h($row['decision_note']) ?></p><?php endif; ?>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    </div>
    <div class="chip-row" style="margin-top:16px">
        <?php if ($page>1): ?><a class="chip" href="?status=<?= adm_h($status) ?>&amp;page=<?= $page-1 ?>">Sebelumnya</a><?php endif; ?>
        <span>Halaman <?= $page ?> / <?= $pages ?></span>
        <?php if ($page<$pages): ?><a class="chip" href="?status=<?= adm_h($status) ?>&amp;page=<?= $page+1 ?>">Berikutnya</a><?php endif; ?>
    </div>
    <?php endif; ?>
</main></div></div></body></html>
