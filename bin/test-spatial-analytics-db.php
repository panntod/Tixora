<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(($argv[1]??'')!=='--isolated'||getenv('TIXORA_OPTIMIZATION_TEST_CONFIRM')!=='yes'){fwrite(STDERR,"Gunakan DB disposable, TIXORA_OPTIMIZATION_TEST_CONFIRM=yes dan --isolated.\n");exit(2);}
require_once __DIR__.'/../api/config/Database.php';
require_once __DIR__.'/../api/helpers/SpatialAnalyticsHelper.php';
if(ConfigHelper::environment()!=='testing'){fwrite(STDERR,"Wajib testing.\n");exit(2);}
// No fixture writes: compare an existing isolated snapshot against independent correlated counts.
try{
    $db=Database::getInstance()->getConnection();$f=SpatialAnalyticsHelper::filters([]);$a=SpatialAnalyticsHelper::load($db,$f);
    $total=(int)$db->query("SELECT count(*) FROM events WHERE deleted_at IS NULL AND status_verifikasi IN ('DRAF','MENUNGGU_TINJAUAN','DISETUJUI','TERBIT','DITOLAK','SELESAI','BATAL')")->fetchColumn();
    if($a['summary']['events']!==$total)throw new RuntimeException('Total mismatch');
    $q=$db->prepare("SELECT (SELECT count(DISTINCT user_id) FROM tickets WHERE event_id=e.id AND deleted_at IS NULL AND status_tiket IN ('AKTIF','SUDAH_PAKAI')) AS confirmed,
      (SELECT count(DISTINCT t.user_id) FROM tickets t WHERE t.event_id=e.id AND t.deleted_at IS NULL AND t.status_tiket='SUDAH_PAKAI' AND t.status_kehadiran IS TRUE AND EXISTS(SELECT 1 FROM ticket_checkin_logs l WHERE l.ticket_id=t.id AND l.event_id=e.id AND l.participant_id=t.user_id AND l.checked_in_at>=t.waktu_daftar)) AS attended,
      (SELECT count(DISTINCT t.user_id) FROM tickets t WHERE t.event_id=e.id AND t.deleted_at IS NULL AND (t.status_tiket IN ('AKTIF','SUDAH_PAKAI') OR (t.status_tiket='MENUNGGU_PEMBAYARAN' AND e.tanggal_mulai>statement_timestamp()::timestamp AND EXISTS(SELECT 1 FROM payments p WHERE p.ticket_id=t.id AND p.user_id=t.user_id AND p.status='MENUNGGU' AND p.batas_waktu>statement_timestamp()::timestamp)))) AS occupied
      FROM events e WHERE id=:id");
    $checked=0;foreach(array_slice($a['items'],0,25) as $it){$q->execute(['id'=>$it['id']]);$r=$q->fetch(PDO::FETCH_ASSOC);if((int)$r['confirmed']!==$it['metrics']['participants']||(int)$r['attended']!==$it['metrics']['attendance']||(int)$r['occupied']!==$it['metrics']['occupied'])throw new RuntimeException('Event metric mismatch; ensure isolated snapshot has no writer or expiring deadline.');++$checked;}
    $empty=SpatialAnalyticsHelper::load($db,SpatialAnalyticsHelper::filters(['statuses'=>'']));if($empty['summary']['events']!==0||$empty['locations'])throw new RuntimeException('Empty filter mismatch');
    echo "PASS total and empty filter; compared $checked mapped event rows. No writes.\n";
    if(!$checked){fwrite(STDERR,"SKIP: no mapped events to compare.\n");exit(3);}
}catch(Throwable $e){fwrite(STDERR,'FAIL: '.get_class($e)."\n");exit(1);}
