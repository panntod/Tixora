<?php
declare(strict_types=1);
// Optional integration test. Commits fixture rows because helper owns transactions.
// Use a DISPOSABLE branch/database, then discard that branch; never use active demo/production.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (($argv[1] ?? '')!=='--isolated' || getenv('TIXORA_LOCATION_TEST_CONFIRM')!=='yes') {
    fwrite(STDERR,"Ditolak. Gunakan database disposable, verifikasi DATABASE_URL, lalu TIXORA_LOCATION_TEST_CONFIRM=yes php bin/test-event-location-db.php --isolated\n"); exit(1);
}
require_once __DIR__ . '/../api/config/Database.php';
require_once __DIR__ . '/../api/helpers/EventLocationHelper.php';
$db=Database::getInstance()->getConnection();
EventLocationHelper::requireReady($db);
$pass=0;
function dbVerify(bool $ok,string $label): void { global $pass; if (!$ok) { throw new RuntimeException('FAIL: '.$label); } $pass++; echo "PASS: $label\n"; }
function dbReject(callable $fn,string $label): void { try {$fn();} catch (DomainException $e) {dbVerify(true,$label);return;} dbVerify(false,$label); }
function addAccount(PDO $db,string $role): string {
    $s=$db->prepare("INSERT INTO users(nama,email,password,role_id,is_active,status_pengajuan) VALUES('Fixture lokasi',:email,'disabled-test-fixture',:role,TRUE,:status) RETURNING id");
    $s->execute(['email'=>bin2hex(random_bytes(12)).'@example.invalid','role'=>$role,'status'=>$role===AuthHelper::ROLE_EVENT_OWNER?'DISETUJUI':null]);return (string)$s->fetchColumn();
}
function addEvent(PDO $db,string $owner,string $status,bool $point=true): string {
    $s=$db->prepare("INSERT INTO events(owner_id,judul_event,deskripsi,kategori,kuota,tanggal_mulai,tanggal_selesai,nama_tempat,kota,status_verifikasi,location)
        VALUES(:owner,'Fixture edit lokasi','Fixture disposable','Seminar',10,LOCALTIMESTAMP+interval '2 days',LOCALTIMESTAMP+interval '3 days','Gedung awal','Malang',:status,".($point?'ST_SetSRID(ST_MakePoint(112.61,-7.94),4326)::geography':'NULL').") RETURNING id");
    $s->execute(['owner'=>$owner,'status'=>$status]);return (string)$s->fetchColumn();
}
function input(PDO $db,string $event,string $venue='Gedung baru'): array {
    $e=EventLocationHelper::event($db,$event);return ['location_revision'=>(string)$e['location_revision'],'nama_tempat'=>$venue,'kota'=>'Malang','latitude'=>'-7.95','longitude'=>'112.62','reason'=>'Fixture perubahan lokasi'];
}
function pending(PDO $db,string $event): string { $s=$db->prepare("SELECT id FROM event_location_requests WHERE event_id=:id AND status='MENUNGGU'");$s->execute(['id'=>$event]);return (string)$s->fetchColumn(); }
try {
    $owner=addAccount($db,AuthHelper::ROLE_EVENT_OWNER);$other=addAccount($db,AuthHelper::ROLE_EVENT_OWNER);$admin=addAccount($db,AuthHelper::ROLE_ADMIN);$user=addAccount($db,AuthHelper::ROLE_USER);
    $draft=addEvent($db,$owner,'DRAF',false);$rejected=addEvent($db,$owner,'DITOLAK');$published=addEvent($db,$owner,'TERBIT');$approved=addEvent($db,$owner,'DISETUJUI');
    $old=input($db,$draft);dbVerify(EventLocationHelper::submit($db,$draft,$owner,$old)==='saved','draft without point saves directly');
    dbReject(fn()=>EventLocationHelper::submit($db,$draft,$owner,$old),'stale tab');
    dbVerify(EventLocationHelper::submit($db,$draft,$owner,input($db,$draft))==='unchanged','no-op');
    dbVerify(EventLocationHelper::submit($db,$rejected,$owner,input($db,$rejected))==='saved','rejected event direct');
    dbReject(fn()=>EventLocationHelper::submit($db,$published,$other,input($db,$published)),'other owner blocked');
    dbReject(fn()=>EventLocationHelper::submit($db,$published,$user,input($db,$published)),'ordinary user blocked');
    $t=$db->prepare("INSERT INTO tickets(event_id,user_id,kode_tiket,jenis_tiket,status_tiket) VALUES(:event,:uid,:code,'Gratis','AKTIF') RETURNING id");
    $t->execute(['event'=>$published,'uid'=>$user,'code'=>bin2hex(random_bytes(10))]);$ticket=(string)$t->fetchColumn();
    dbVerify(EventLocationHelper::submit($db,$published,$owner,input($db,$published))==='requested','published submits without applying');
    $req=pending($db,$published);dbVerify(EventLocationHelper::event($db,$published)['nama_tempat']==='Gedung awal','official location unchanged while pending');
    dbReject(fn()=>EventLocationHelper::submit($db,$published,$owner,input($db,$published,'Lokasi lain')),'duplicate pending');
    dbReject(fn()=>EventLocationHelper::decide($db,$req,$owner,AuthHelper::ROLE_EVENT_OWNER,'DISETUJUI',null),'owner cannot approve');
    EventLocationHelper::decide($db,$req,$admin,AuthHelper::ROLE_ADMIN,'DISETUJUI',null);
    $e=EventLocationHelper::event($db,$published);dbVerify($e['nama_tempat']==='Gedung baru' && abs((float)$e['latitude']+7.95)<1e-8 && abs((float)$e['longitude']-112.62)<1e-8 && $e['status_verifikasi']==='TERBIT' && (int)$e['kuota']===10,'approval applies WGS84, keeps lifecycle and quota');
    $stmt=$db->prepare('SELECT status_tiket FROM tickets WHERE id=:id');$stmt->execute(['id'=>$ticket]);dbVerify($stmt->fetchColumn()==='AKTIF','ticket retained');
    dbReject(fn()=>EventLocationHelper::decide($db,$req,$admin,AuthHelper::ROLE_ADMIN,'DISETUJUI',null),'double approval');
    dbVerify(EventLocationHelper::submit($db,$approved,$owner,input($db,$approved))==='requested','approved submits');
    $req2=pending($db,$approved);EventLocationHelper::decide($db,$req2,$admin,AuthHelper::ROLE_ADMIN,'DITOLAK','Alasan uji penolakan');
    dbVerify(EventLocationHelper::event($db,$approved)['nama_tempat']==='Gedung awal','rejection retains official location');
    EventLocationHelper::submit($db,$approved,$owner,input($db,$approved));$req3=pending($db,$approved);
    EventLocationHelper::decide($db,$req3,$owner,AuthHelper::ROLE_EVENT_OWNER,'DITARIK',null,$approved);
    dbVerify(pending($db,$approved)==='','withdraw removes pending, history stays');
    EventLocationHelper::submit($db,$approved,$owner,input($db,$approved));$req4=pending($db,$approved);
    // Simulate intervening change via database fixture, revision trigger must catch it.
    $db->prepare("UPDATE events SET tanggal_mulai=tanggal_mulai+interval '1 hour' WHERE id=:id")->execute(['id'=>$approved]);
    dbReject(fn()=>EventLocationHelper::decide($db,$req4,$admin,AuthHelper::ROLE_ADMIN,'DISETUJUI',null),'stale proposal after schedule change');
    EventLocationHelper::decide($db,$req4,$admin,AuthHelper::ROLE_ADMIN,'DITOLAK','Jadwal berubah');
    // Legacy attendance is also blocked; phase 021 requires log and ticket in same transaction.
    $db->beginTransaction();$db->prepare("UPDATE tickets SET status_tiket='SUDAH_PAKAI',status_kehadiran=TRUE WHERE id=:id")->execute(['id'=>$ticket]);
    $db->prepare('INSERT INTO ticket_checkin_logs(ticket_id,event_id,participant_id,scanned_by) VALUES(:ticket,:event,:user,:scanner)')->execute(['ticket'=>$ticket,'event'=>$published,'user'=>$user,'scanner'=>$owner]);$db->commit();
    dbReject(fn()=>EventLocationHelper::submit($db,$published,$owner,input($db,$published,'Gedung ketiga')),'check-in blocks location change');
    foreach (['MENUNGGU_TINJAUAN','SELESAI','BATAL'] as $status) { $ev=addEvent($db,$owner,$status);dbReject(fn()=>EventLocationHelper::submit($db,$ev,$owner,input($db,$ev)),'blocked '.$status); }
    $past=addEvent($db,$owner,'TERBIT');$db->prepare("UPDATE events SET tanggal_mulai=LOCALTIMESTAMP-interval '1 hour' WHERE id=:id")->execute(['id'=>$past]);
    dbReject(fn()=>EventLocationHelper::submit($db,$past,$owner,input($db,$past)),'started event blocked');
    $soft=addEvent($db,$owner,'DRAF');$db->prepare('UPDATE events SET deleted_at=LOCALTIMESTAMP WHERE id=:id')->execute(['id'=>$soft]);
    dbReject(fn()=>EventLocationHelper::submit($db,$soft,$owner,['location_revision'=>'0','nama_tempat'=>'B','kota'=>'Malang','latitude'=>'1','longitude'=>'2','reason'=>'Fixture']),'soft-deleted event blocked');
    $stmt=$db->prepare("SELECT count(*) FROM event_owner_action_logs WHERE event_id=:id AND target_type='event_location'");$stmt->execute(['id'=>$published]);dbVerify((int)$stmt->fetchColumn()===3,'request + approval + applied audits');
    echo "TOTAL $pass PASS. Fixture tetap berada pada branch disposable; hapus branch pengujian setelah review.\n";
} catch (Throwable $e) { if ($db->inTransaction()) {$db->rollBack();} fwrite(STDERR,'FAIL: '.$e->getMessage()."\n");exit(1); }
