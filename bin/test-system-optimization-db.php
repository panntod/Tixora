<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(($argv[1]??'')!=='--isolated'||getenv('TIXORA_OPTIMIZATION_TEST_CONFIRM')!=='yes'){fwrite(STDERR,"Wajib database disposable dan konfirmasi eksplisit.\n");exit(2);}
require_once __DIR__.'/../api/config/Database.php';
require_once __DIR__.'/../api/helpers/EventMetricsHelper.php';
require_once __DIR__.'/../api/helpers/AccountLifecycleHelper.php';
if(ConfigHelper::environment()!=='testing'||!PaymentHelper::isSandbox()){fwrite(STDERR,"Wajib testing dan sandbox eksplisit.\n");exit(2);}
$db=Database::getInstance()->getConnection();PaymentHelper::ensureSchema($db);
$n=0;
function check(bool $v,string $label):void{global $n;if(!$v)throw new RuntimeException($label);++$n;echo "PASS: $label\n";}
function returning(PDO $db,string $sql,array $params=[]):string{$s=$db->prepare($sql);$s->execute($params);return (string)$s->fetchColumn();}
function account(PDO $db,string $role):string{return returning($db,"INSERT INTO users(nama,email,password,role_id,is_active,status_pengajuan) VALUES('Fixture optimization',:email,'disabled-fixture',:role,TRUE,:status) RETURNING id",['email'=>bin2hex(random_bytes(12)).'@example.invalid','role'=>$role,'status'=>$role===AuthHelper::ROLE_EVENT_OWNER?'DISETUJUI':null]);}
function event(PDO $db,string $owner,bool $ended=false):string{$start=$ended?"-interval '2 hours'":"+interval '2 days'";$end=$ended?"-interval '1 hour'":"+interval '3 days'";return returning($db,"INSERT INTO events(owner_id,judul_event,deskripsi,kategori,kuota,tanggal_mulai,tanggal_selesai,nama_tempat,kota,status_verifikasi) VALUES(:owner,'Fixture optimization','Disposable','Seminar',10,LOCALTIMESTAMP $start,LOCALTIMESTAMP $end,'Fixture','Malang','TERBIT') RETURNING id",['owner'=>$owner]);}
function order(PDO $db,string $event,string $user,bool $due):string{$db->beginTransaction();$cat=returning($db,"INSERT INTO ticket_categories(event_id,nama_kategori,kuota,wajib_ktm,harga) VALUES(:event,'Fixture',2,FALSE,10000) RETURNING id",['event'=>$event]);$tid=returning($db,"INSERT INTO tickets(event_id,ticket_category_id,user_id,kode_tiket,jenis_tiket,status_tiket,waktu_daftar) VALUES(:event,:cat,:uid,:code,'Fixture','MENUNGGU_PEMBAYARAN',LOCALTIMESTAMP-interval '2 hours') RETURNING id",['event'=>$event,'cat'=>$cat,'uid'=>$user,'code'=>bin2hex(random_bytes(12))]);$order=PaymentHelper::generateOrderId();$deadline=$due?"-interval '1 hour'":"+interval '1 hour'";returning($db,"INSERT INTO payments(ticket_id,user_id,order_id,jumlah,status,created_at,batas_waktu,snapshot_harga) VALUES(:ticket,:uid,:order,10000,'MENUNGGU',LOCALTIMESTAMP-interval '2 hours',LOCALTIMESTAMP $deadline,10000) RETURNING id",['ticket'=>$tid,'uid'=>$user,'order'=>$order]);$db->commit();return $order;}
try {
    $owner=account($db,AuthHelper::ROLE_EVENT_OWNER);$user=account($db,AuthHelper::ROLE_USER);$other=account($db,AuthHelper::ROLE_USER);
    $ev=event($db,$owner);$o=order($db,$ev,$user,false);$due=order($db,$ev,$other,true);
    $before=EventMetricsHelper::eventSummary($db,$ev);check((int)$before['pendaftar']===1,'expired pending does not occupy seat');check((int)$before['menunggu']===1,'pending count');
    check(returning($db,'SELECT status FROM payments WHERE order_id=:o',['o'=>$due])==='MENUNGGU','metrics do not mutate');
    $sum=EventMetricsHelper::ownerSummary($db,$owner);check($sum['total_pendaftar']===1,'owner aggregate matches detail');
    check(PaymentHelper::chooseMethod($db,$o,$user,'VA_BCA'),'method chosen');check(PaymentHelper::markPaid($db,$o,$user)==='PAID','settled');
    $after=EventMetricsHelper::eventSummary($db,$ev);check((int)$after['pendaftar']===1&&(int)$after['pendapatan']===10000,'settled metrics');
    $_SESSION['auth_fingerprint']=hash('sha256','disabled-fixture');
    $blocked=false;try{AccountLifecycleHelper::retire($db,$owner,AuthHelper::ROLE_EVENT_OWNER);}catch(DomainException $e){$blocked=true;}check($blocked,'owner active event blocks retirement');
    AccountLifecycleHelper::retire($db,$other,AuthHelper::ROLE_USER);
    check(returning($db,'SELECT count(*) FROM users WHERE id=:id AND deleted_at IS NOT NULL',['id'=>$other])==='1','retired user retained');
    check(returning($db,'SELECT count(*) FROM payments WHERE order_id=:o',['o'=>$due])==='1','history retained');
    echo "TOTAL: $n PASS; discard disposable branch.\n";
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();fwrite(STDERR,'FAIL: '.get_class($e).' code='.$e->getCode()."\n");exit(1);}
