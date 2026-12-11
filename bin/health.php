<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../api/config/Database.php';
require_once __DIR__.'/../api/helpers/SchemaHelper.php';
require_once __DIR__.'/../api/helpers/MailHelper.php';
try {
    ConfigHelper::boot();ConfigHelper::publicUrl();ConfigHelper::qrSecret();
    $db=Database::getInstance()->getConnection();SchemaHelper::requireCurrent($db);
    $counts=$db->query("SELECT
     (SELECT count(*) FROM payments p JOIN tickets t ON t.id=p.ticket_id JOIN events e ON e.id=t.event_id WHERE p.status='MENUNGGU' AND LEAST(p.batas_waktu,e.tanggal_mulai)<=clock_timestamp()::timestamp) AS overdue_payments,
     (SELECT count(*) FROM events WHERE deleted_at IS NULL AND status_verifikasi='TERBIT' AND tanggal_selesai<=clock_timestamp()::timestamp) AS ended_events,
     (SELECT count(*) FROM spatial_geocode_cache WHERE expires_at<=clock_timestamp()::timestamp) AS expired_geocode,
     (SELECT count(*) FROM rate_limits WHERE created_at<clock_timestamp()::timestamp-interval '24 hours') AS old_rate_limits")->fetch(PDO::FETCH_ASSOC);
    echo json_encode(['status'=>'ok','environment'=>ConfigHelper::environment(),'sandbox'=>ConfigHelper::sandbox(),'mail_configured'=>MailHelper::isConfigured(),'media_directory_writable'=>is_writable(dirname(__DIR__).'/assets/uploads'),'backlog'=>array_map('intval',$counts)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){fwrite(STDERR,"Health check gagal: ".get_class($e)."\n");exit(1);}
