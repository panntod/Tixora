<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
// Pure tests: no DB connection, no mail, no live service.
ob_start(); // Keep CLI headers available for the session/CSRF test.
function setting(string $k, ?string $v): void {unset($_ENV[$k],$_SERVER[$k]);putenv($v===null?$k:"$k=$v");}
foreach(['TIXORA_ENV'=>'testing','APP_ENV'=>'testing','APP_TIMEZONE'=>'Asia/Jakarta','TIXORA_PAYMENT_SANDBOX'=>'true','TIXORA_FORCE_HTTPS'=>'false','TIXORA_TRUSTED_PROXIES'=>'','TIXORA_PUBLIC_URL'=>'http://localhost:8080','TIXORA_QR_SECRET'=>bin2hex(random_bytes(32))] as $k=>$v)setting($k,$v);
require_once __DIR__.'/../api/helpers/ConfigHelper.php';
require_once __DIR__.'/../api/helpers/PaymentHelper.php';
require_once __DIR__.'/../api/helpers/TicketLinkHelper.php';
require_once __DIR__.'/../api/helpers/MailHelper.php';
require_once __DIR__.'/../api/helpers/EventWorkflowHelper.php';
$n=0;
function ok(bool $v,string $label):void{global $n;if(!$v){fwrite(STDERR,"FAIL: $label\n");exit(1);}++$n;echo "PASS: $label\n";}
function rejects(callable $fn,string $label):void{try{$fn();}catch(RuntimeException $e){ok(true,$label);return;}ok(false,$label);}
setting('TIXORA_ENV','staging');setting('APP_ENV','staging');setting('TIXORA_PUBLIC_URL','https://example.test/tixora/');
ok(ConfigHelper::environment()==='staging','staging canonical');ok(PaymentHelper::isSandbox(),'staging sandbox');
$code='TEST-QR';$sig=TicketLinkHelper::sign($code);
ok(strlen($sig)===24 && TicketLinkHelper::verify($code,$sig),'HMAC verifies');ok(!TicketLinkHelper::verify('OTHER',$sig),'tampered code rejected');ok(!TicketLinkHelper::verify($code,str_repeat('0',24)),'tampered signature rejected');
ok(str_starts_with(TicketLinkHelper::url($code),'https://example.test/tixora/e-ticket?'),'canonical subfolder QR');ok(MailHelper::publicUrl('/atur-ulang-kata-sandi')==='https://example.test/tixora/atur-ulang-kata-sandi','canonical reset');
setting('TIXORA_ENV','production');setting('APP_ENV','prod');ok(!PaymentHelper::isSandbox(),'production sandbox denied even opt-in');ok(!PaymentHelper::isLiveGatewayConfigured(),'no live gateway');ok(TicketLinkHelper::verify($code,$sig),'same key survives env change');
setting('APP_ENV','staging');rejects(fn()=>ConfigHelper::environment(),'conflict fails closed');ok(!PaymentHelper::isSandbox(),'conflict cannot enable sandbox');setting('APP_ENV','production');
setting('TIXORA_PUBLIC_URL','http://example.test');rejects(fn()=>TicketLinkHelper::url($code),'production HTTP blocked');setting('TIXORA_PUBLIC_URL','https://example.test?a=b');rejects(fn()=>ConfigHelper::publicUrl(),'query blocked');setting('TIXORA_PUBLIC_URL','https://user:pw@example.test');rejects(fn()=>ConfigHelper::publicUrl(),'userinfo blocked');setting('TIXORA_PUBLIC_URL','https://example.test');
setting('TIXORA_QR_SECRET','short');rejects(fn()=>TicketLinkHelper::sign($code),'short secret blocked');setting('TIXORA_QR_SECRET',str_repeat('a',64));rejects(fn()=>ConfigHelper::qrSecret(),'repeated secret blocked');setting('TIXORA_QR_SECRET','replace-with-a-secret-value-of-length-32');rejects(fn()=>ConfigHelper::qrSecret(),'placeholder blocked');setting('TIXORA_QR_SECRET',bin2hex(random_bytes(32)));ok(!TicketLinkHelper::verify($code,$sig),'rotation invalidates old signature');
setting('TIXORA_ENV','dev');setting('APP_ENV','development');ok(ConfigHelper::environment()==='development','aliases normalized');setting('TIXORA_PAYMENT_SANDBOX','false');ok(!PaymentHelper::isSandbox(),'explicit false');setting('TIXORA_PAYMENT_SANDBOX','maybe');rejects(fn()=>ConfigHelper::boot(),'invalid bool fails');setting('TIXORA_PAYMENT_SANDBOX','true');
$_SERVER['REMOTE_ADDR']='192.0.2.10';$_SERVER['HTTP_X_FORWARDED_PROTO']='https';unset($_SERVER['HTTPS']);ok(!ConfigHelper::httpsRequest(),'untrusted header ignored');setting('TIXORA_TRUSTED_PROXIES','192.0.2.10');ok(ConfigHelper::httpsRequest(),'trusted proxy header');setting('TIXORA_TRUSTED_PROXIES','0.0.0.0/0');rejects(fn()=>ConfigHelper::trustedProxies(),'wildcard CIDR blocked');setting('TIXORA_TRUSTED_PROXIES','');
setting('APP_TIMEZONE','UTC');rejects(fn()=>ConfigHelper::timezone(),'unsupported timezone');setting('APP_TIMEZONE','Asia/Jakarta');setting('PORT','65536');rejects(fn()=>ConfigHelper::port('PORT',80),'invalid port');setting('PORT','8080');ok(ConfigHelper::port('PORT',80)===8080,'valid port');
setting('TIXORA_ENV','unknown');rejects(fn()=>ConfigHelper::environment(),'unknown env');setting('TIXORA_ENV','development');
$f=tempnam(sys_get_temp_dir(),'txenv');try{setting('TIXORA_TEST_EMPTY','');file_put_contents($f,"TIXORA_TEST_EMPTY=must_not_override\n");EnvHelper::load($f);ok(getenv('TIXORA_TEST_EMPTY')==='','explicit empty env preserved');}finally{unlink($f);}
$user=['is_active'=>'t','role_id'=>AuthHelper::ROLE_USER,'deleted_at'=>null,'status_pengajuan'=>null];ok(AuthHelper::accountAllowed($user),'active user allowed');ok(!AuthHelper::accountAllowed(array_replace($user,['deleted_at'=>'2020-01-01'])),'deleted user blocked');ok(!AuthHelper::accountAllowed(array_replace($user,['is_active'=>'f'])),'postgres f blocked');ok(!AuthHelper::accountAllowed(array_replace($user,['role_id'=>AuthHelper::ROLE_EVENT_OWNER,'status_pengajuan'=>'MENUNGGU'])),'pending owner blocked');ok(AuthHelper::accountAllowed(array_replace($user,['role_id'=>AuthHelper::ROLE_EVENT_OWNER,'status_pengajuan'=>'DISETUJUI'])),'approved owner allowed');ok(!AuthHelper::accountAllowed(array_replace($user,['role_id'=>'unknown'])),'unknown role blocked');ok(!AuthHelper::verifyCsrfToken(['invalid']),'array CSRF blocked');
ok(EventWorkflowHelper::canTransition('TERBIT','SELESAI','SYSTEM'),'system completion allowed');ok(!EventWorkflowHelper::canTransition('TERBIT','SELESAI',AuthHelper::ROLE_EVENT_OWNER),'owner cannot complete via workflow');
echo "TOTAL: $n PASS (pure PHP; no DB/browser)\n";
