<?php
declare(strict_types=1);
// Commits fixtures, never run on active databases. Discard the entire disposable branch after testing.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(($argv[1]??'')!=='--isolated'||getenv('TIXORA_HARDENING_TEST_CONFIRM')!=='yes'){fwrite(STDERR,"Ditolak: gunakan branch disposable dan konfirmasi eksplisit.\n");exit(2);}
require_once __DIR__.'/../api/config/Database.php';
require_once __DIR__.'/../api/helpers/PaymentHelper.php';
require_once __DIR__.'/../api/helpers/EventWorkflowHelper.php';
if(ConfigHelper::environment()!=='testing'||!PaymentHelper::isSandbox()){fwrite(STDERR,"Wajib testing dan sandbox eksplisit.\n");exit(2);}
$db=Database::getInstance()->getConnection();PaymentHelper::ensureSchema($db);
$n=0;
function check(bool $v,string $label):void{global $n;if(!$v)throw new RuntimeException($label);++$n;echo "PASS: $label\n";}
function returning(PDO $db,string $sql,array $params=[]):string{$s=$db->prepare($sql);$s->execute($params);return (string)$s->fetchColumn();}
function account(PDO $db,string $role):string{return returning($db,"INSERT INTO users(nama,email,password,role_id,is_active,status_pengajuan) VALUES('Fixture hardening',:email,'disabled-fixture',:role,TRUE,:status) RETURNING id",['email'=>bin2hex(random_bytes(12)).'@example.invalid','role'=>$role,'status'=>$role===AuthHelper::ROLE_EVENT_OWNER?'DISETUJUI':null]);}
function event(PDO $db,string $owner,bool $ended=false):string{$start=$ended?"-interval '2 hours'":"+interval '2 days'";$end=$ended?"-interval '1 hour'":"+interval '3 days'";return returning($db,"INSERT INTO events(owner_id,judul_event,deskripsi,kategori,kuota,tanggal_mulai,tanggal_selesai,nama_tempat,kota,status_verifikasi) VALUES(:owner,'Fixture hardening','Disposable','Seminar',10,LOCALTIMESTAMP $start,LOCALTIMESTAMP $end,'Fixture','Malang','TERBIT') RETURNING id",['owner'=>$owner]);}
function order(PDO $db,string $event,string $user,bool $due):string{$db->beginTransaction();$cat=returning($db,"INSERT INTO ticket_categories(event_id,nama_kategori,kuota,wajib_ktm,harga) VALUES(:event,'Fixture',2,FALSE,10000) RETURNING id",['event'=>$event]);$tid=returning($db,"INSERT INTO tickets(event_id,ticket_category_id,user_id,kode_tiket,jenis_tiket,status_tiket,waktu_daftar) VALUES(:event,:cat,:uid,:code,'Fixture','MENUNGGU_PEMBAYARAN',LOCALTIMESTAMP-interval '2 hours') RETURNING id",['event'=>$event,'cat'=>$cat,'uid'=>$user,'code'=>bin2hex(random_bytes(12))]);$order=PaymentHelper::generateOrderId();$deadline=$due?"-interval '1 hour'":"+interval '1 hour'";returning($db,"INSERT INTO payments(ticket_id,user_id,order_id,jumlah,status,created_at,batas_waktu,snapshot_harga) VALUES(:ticket,:uid,:order,10000,'MENUNGGU',LOCALTIMESTAMP-interval '2 hours',LOCALTIMESTAMP $deadline,10000) RETURNING id",['ticket'=>$tid,'uid'=>$user,'order'=>$order]);$db->commit();return $order;}
try{$owner=account($db,AuthHelper::ROLE_EVENT_OWNER);$user=account($db,AuthHelper::ROLE_USER);$other=account($db,AuthHelper::ROLE_USER);$ev=event($db,$owner);$o=order($db,$ev,$user,false);
check(!PaymentHelper::chooseMethod($db,$o,$other,'VA_BCA'),'wrong owner blocked');check(PaymentHelper::chooseMethod($db,$o,$user,'VA_BCA'),'method chosen');check(PaymentHelper::markPaid($db,$o,$user)==='PAID','atomic settlement');check(PaymentHelper::markPaid($db,$o,$user)==='PAID','settlement idempotent');
$ev2=event($db,$owner);$due=order($db,$ev2,$user,true);check(PaymentHelper::markPaid($db,$due,$user)==='EXPIRED','overdue cannot settle');check(returning($db,'SELECT t.status_tiket FROM tickets t JOIN payments p ON p.ticket_id=t.id WHERE p.order_id=:o',['o'=>$due])==='BATAL','expired seat released');
$ev3=event($db,$owner);$cancel=order($db,$ev3,$user,false);check(PaymentHelper::cancelOrder($db,$cancel,$user),'cancel pending');check(PaymentHelper::markPaid($db,$cancel,$user)==='CANCELLED','cancel cannot settle');
$ended=event($db,$owner,true);EventWorkflowHelper::transition($db,$ended,'','SYSTEM','SELESAI','Fixture');check(returning($db,'SELECT status_verifikasi FROM events WHERE id=:id',['id'=>$ended])==='SELESAI','system completion');check(returning($db,"SELECT count(*) FROM event_status_audit_logs WHERE event_id=:id AND actor_role='SYSTEM' AND new_status='SELESAI'",['id'=>$ended])==='1','system audit');
echo "TOTAL $n PASS; discard disposable branch after review.\n";
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();fwrite(STDERR,'FAIL: '.get_class($e).' code='.$e->getCode()."\n");exit(1);}
