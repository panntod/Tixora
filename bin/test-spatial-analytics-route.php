<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
// Run real router in child CLI with isolated session directory; anonymous requests must not connect to DB.
$dir=sys_get_temp_dir().'/tixora-route-'.bin2hex(random_bytes(8));mkdir($dir,0700);
$code=<<<'CODE'
ini_set('session.save_path',$argv[2]);
$_SERVER['REQUEST_METHOD']=$argv[1];$_SERVER['REQUEST_URI']='/api/spatial/admin-analytics';$_SERVER['SCRIPT_NAME']='/api/index.php';$_SERVER['REMOTE_ADDR']='127.0.0.1';$_GET=[];
register_shutdown_function(static fn()=>fwrite(STDERR,'HTTP_STATUS='.http_response_code()."\n"));
require 'api/index.php';
CODE;
$env=array_replace(getenv(),['TIXORA_ENV'=>'testing','APP_ENV'=>'testing','TIXORA_FORCE_HTTPS'=>'false','TIXORA_TRUSTED_PROXIES'=>'','APP_TIMEZONE'=>'Asia/Jakarta','TIXORA_PUBLIC_URL'=>'http://localhost','TIXORA_QR_SECRET'=>bin2hex(random_bytes(32)),'TIXORA_PAYMENT_SANDBOX'=>'false','AUTO_MIGRATE'=>'false','DATABASE_URL'=>'postgresql://fixture:fixture@127.0.0.1:1/never_connect']);
try{foreach([['GET',401,'UNAUTHENTICATED'],['POST',405,'METHOD_NOT_ALLOWED']] as [$method,$status,$expected]){
    $proc=proc_open([PHP_BINARY,'-r',$code,$method,$dir],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),$env);if(!is_resource($proc))throw new RuntimeException('Child failed');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);fclose($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[2]);$rc=proc_close($proc);$j=json_decode($out,true);
    if($rc!==0||($j['error']['code']??'')!==$expected||!str_contains($err,'HTTP_STATUS='.$status))throw new RuntimeException('Router response mismatch '.$method);
    echo "PASS $method $status $expected\n";
}}finally{foreach(glob($dir.'/*')?:[] as $p)unlink($p);rmdir($dir);}
echo "TOTAL 2 PASS (CLI router, no authenticated session/DB).\n";
