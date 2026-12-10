<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/../api/config/Database.php';
require_once __DIR__.'/../api/helpers/PaymentHelper.php';
require_once __DIR__.'/../api/helpers/EventWorkflowHelper.php';
$dry=false; $limit=100;
foreach(array_slice($argv,1) as $arg) {
    if($arg==='--dry-run') $dry=true;
    elseif(preg_match('/^--limit=([1-9][0-9]{0,2})$/D',$arg,$m) && (int)$m[1]<=500) $limit=(int)$m[1];
    else {fwrite(STDERR,"Pemakaian: php bin/maintenance.php [--dry-run] [--limit=1..500]\n");exit(2);}
}
$db=Database::getInstance()->getConnection();
try {
    PaymentHelper::ensureSchema($db);
    if ($dry) {
        $due=$db->query("SELECT COUNT(*) FROM payments p JOIN tickets t ON t.id=p.ticket_id JOIN events e ON e.id=t.event_id WHERE p.status='MENUNGGU' AND t.status_tiket='MENUNGGU_PEMBAYARAN' AND LEAST(p.batas_waktu,e.tanggal_mulai)<=clock_timestamp()::timestamp")->fetchColumn();
        $ended=$db->query("SELECT COUNT(*) FROM events WHERE deleted_at IS NULL AND status_verifikasi='TERBIT' AND tanggal_selesai<=clock_timestamp()::timestamp")->fetchColumn();
        echo "[DRY RUN] pembayaran_due=$due acara_berakhir=$ended limit=$limit; tidak ada perubahan\n";exit(0);
    }
    $expired=PaymentHelper::expireOverdue($db,$limit); $complete=0;
    $ids=$db->query("SELECT id FROM events e WHERE deleted_at IS NULL AND status_verifikasi='TERBIT' AND tanggal_selesai<=clock_timestamp()::timestamp
      AND NOT EXISTS(SELECT 1 FROM tickets t WHERE t.event_id=e.id AND t.status_tiket='MENUNGGU_PEMBAYARAN') ORDER BY tanggal_selesai,id LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);
    foreach($ids as $id) {
        $db->beginTransaction();
        try {
            $lock=$db->prepare("SELECT id FROM events WHERE id=:id AND deleted_at IS NULL AND status_verifikasi='TERBIT' FOR UPDATE SKIP LOCKED");
            $lock->execute(['id'=>$id]);
            if ($lock->fetchColumn()) {EventWorkflowHelper::transition($db,(string)$id,'','SYSTEM','SELESAI','Acara berakhir; maintenance terjadwal.');$complete++;}
            $db->commit();
        } catch(EventWorkflowException $e) {if($db->inTransaction())$db->rollBack(); if(!in_array($e->reason,['PENDING_PAYMENT','EVENT_NOT_ENDED','INVALID_TRANSITION','NOT_FOUND'],true)) throw $e;}
        catch(Throwable $e) {if($db->inTransaction())$db->rollBack();throw $e;}
    }
    echo "[OK] pembayaran_expired=$expired acara_selesai=$complete limit=$limit\n";
} catch(Throwable $e) {if($db->inTransaction())$db->rollBack();fwrite(STDERR,'[ERROR] Maintenance gagal; transaksi sebelumnya mungkin sudah committed. code='.$e->getCode()."\n");exit(1);}
