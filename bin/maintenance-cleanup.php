<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/../api/config/Database.php';
require_once __DIR__.'/../api/helpers/SchemaHelper.php';
$apply=false; $limit=1000;
foreach(array_slice($argv,1) as $arg){
    if($arg==='--apply') $apply=true;
    elseif($arg==='--dry-run') {if($apply){fwrite(STDERR,"Pilih satu mode.\n");exit(2);}}
    elseif(preg_match('/^--limit=([0-9]{1,5})$/D',$arg,$m) && (int)$m[1]>=1 && (int)$m[1]<=10000) $limit=(int)$m[1];
    else {fwrite(STDERR,"Gunakan --dry-run (default) atau --apply [--limit=1..10000].\n");exit(2);}
}
if($apply && in_array('--dry-run',$argv,true)){fwrite(STDERR,"Pilih satu mode.\n");exit(2);}
try {
    $db=Database::getInstance()->getConnection(); SchemaHelper::requireCurrent($db);
    $targets=[['rate_limits','id',"created_at < clock_timestamp()::timestamp - interval '24 hours'",'created_at'],['spatial_geocode_cache','query_hash','expires_at <= clock_timestamp()::timestamp','expires_at']];
    foreach($targets as [$table,$key,$condition,$sort]){
        if(!$apply){$n=(int)$db->query("SELECT count(*) FROM $table WHERE $condition")->fetchColumn(); echo "$table eligible=$n (dry-run)\n";continue;}
        $db->beginTransaction(); $db->exec("SET LOCAL lock_timeout='2s'");
        $stmt=$db->query("WITH victims AS (SELECT $key FROM $table WHERE $condition ORDER BY $sort,$key LIMIT $limit FOR UPDATE SKIP LOCKED) DELETE FROM $table t USING victims v WHERE t.$key=v.$key AND $condition");
        $n=$stmt->rowCount();$db->commit();echo "$table removed=$n\n";
    }
} catch(Throwable $e){if(isset($db)&&$db->inTransaction())$db->rollBack();fwrite(STDERR,"Cleanup gagal: ".get_class($e)."\n");exit(1);}
