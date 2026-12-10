<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../api/config/Database.php';
require_once __DIR__.'/../api/helpers/AuthHelper.php';
require_once __DIR__.'/../api/helpers/SchemaHelper.php';
if(($argv[1]??'')!=='--confirm-demo'||ConfigHelper::environment()==='production'){fwrite(STDERR,"Hanya untuk DB nonproduction kosong: --confirm-demo.\n");exit(2);}
$pw=ConfigHelper::raw('TIXORA_DEMO_PASSWORD')??'';
if(strlen($pw)<12||strlen($pw)>72||str_contains($pw,"\0")){fwrite(STDERR,"TIXORA_DEMO_PASSWORD wajib 12–72 byte.\n");exit(2);}
$db=Database::getInstance()->getConnection();
try {
    SchemaHelper::requireCurrent($db); $db->beginTransaction();
    $db->exec('LOCK TABLE users,events IN SHARE ROW EXCLUSIVE MODE');
    if((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn()!==0||(int)$db->query('SELECT COUNT(*) FROM events')->fetchColumn()!==0)throw new RuntimeException('DB bukan kosong.');
    $st=$db->prepare('INSERT INTO users(nama,email,password,role_id,is_active,status_pengajuan,password_changed_at) VALUES(:name,:email,:pw,:role,TRUE,:status,clock_timestamp())');
    foreach([['Admin Demo','admin.demo@example.test',AuthHelper::ROLE_ADMIN,null],['Owner Demo','owner.demo@example.test',AuthHelper::ROLE_EVENT_OWNER,'DISETUJUI'],['Peserta Demo','peserta.demo@example.test',AuthHelper::ROLE_USER,null]] as [$name,$email,$role,$status]) {
        $st->execute(['name'=>$name,'email'=>$email,'role'=>$role,'status'=>$status,'pw'=>password_hash($pw,PASSWORD_BCRYPT)]);
    }
    $db->commit();echo "[OK] Tiga akun demo dibuat; tidak ada acara atau data historis yang diubah.\n";
} catch(Throwable $e){if($db->inTransaction())$db->rollBack();fwrite(STDERR,"[ERROR] Seed gagal; hanya DB kosong terisolasi.\n");exit(1);}
