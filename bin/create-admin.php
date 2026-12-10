<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(($argv[1]??'')!=='--confirm-first-admin'){fwrite(STDERR,"Gunakan --confirm-first-admin dengan env provisioning.\n");exit(2);}
require_once __DIR__.'/../api/config/Database.php';
require_once __DIR__.'/../api/helpers/AuthHelper.php';
require_once __DIR__.'/../api/helpers/SchemaHelper.php';
$email=ConfigHelper::raw('TIXORA_INITIAL_ADMIN_EMAIL')??'';
$name=trim(ConfigHelper::raw('TIXORA_INITIAL_ADMIN_NAME')??'');
$pw=ConfigHelper::raw('TIXORA_INITIAL_ADMIN_PASSWORD')??'';
if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>255||strlen($name)<3||strlen($name)>255||strlen($pw)<16||strlen($pw)>72||str_contains($pw,"\0")){fwrite(STDERR,"[ERROR] Isi email, nama (3–255 byte) dan password (16–72 byte).\n");exit(2);}
$db=Database::getInstance()->getConnection();
try {
    SchemaHelper::requireCurrent($db); $db->beginTransaction();
    $db->exec('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
    $st=$db->prepare('SELECT 1 FROM users WHERE role_id=:role LIMIT 1');$st->execute(['role'=>AuthHelper::ROLE_ADMIN]);
    if($st->fetchColumn())throw new RuntimeException('Admin sudah ada.');
    $st=$db->prepare('INSERT INTO users(nama,email,password,role_id,is_active,password_changed_at) VALUES(:name,:email,:pw,:role,TRUE,clock_timestamp())');
    $st->execute(['name'=>$name,'email'=>$email,'pw'=>password_hash($pw,PASSWORD_BCRYPT),'role'=>AuthHelper::ROLE_ADMIN]);
    $db->commit();echo "[OK] Admin pertama dibuat. Hapus env provisioning dari runtime.\n";
} catch(Throwable $e){if($db->inTransaction())$db->rollBack();fwrite(STDERR,"[ERROR] Bootstrap Admin gagal; pastikan belum ada Admin dan schema siap.\n");exit(1);}
