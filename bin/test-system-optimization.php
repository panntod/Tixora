<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
foreach(['CsvHelper','SpatialHelper','UploadHelper','EventMetricsHelper','AccountLifecycleHelper'] as $name)require_once __DIR__.'/../api/helpers/'.$name.'.php';
$n=0;$failed=0;
function ok(bool $v,string $name):void{global $n,$failed;if($v){++$n;echo "PASS: $name\n";}else{++$failed;echo "FAIL: $name\n";}}
function rejects(callable $f,string $label):void{try{$f();ok(false,$label);}catch(RuntimeException|LogicException $e){ok(true,$label);}}
foreach(['=1+1','+123','-foo','@SUM(1)','  =1',"\tformula","\nline","\x01=1","\u{FEFF}=1"] as $i=>$v)ok(CsvHelper::cell($v)==="'".$v,'CSV dangerous prefix '.($i+1));
ok(CsvHelper::cell('normal')==='normal','CSV normal text');ok(CsvHelper::cell(12)===12,'CSV numeric');ok(CsvHelper::cell(null)===null,'CSV null');ok(CsvHelper::cell("'=1")==="'=1",'CSV idempotent');
$f=fopen('php://temp','w+');CsvHelper::write($f,['a,b','"quote"','=1',42]);rewind($f);ok(fgetcsv($f,0,',','"','')===['a,b','"quote"',"'=1",'42'],'CSV roundtrip');fclose($f);
ok(EventMetricsHelper::quotaRemaining(100,20)===80,'quota available');ok(EventMetricsHelper::quotaRemaining(10,12)===0,'quota clamp');ok(EventMetricsHelper::quotaRemaining(0,0)===0,'zero quota');
ok(str_contains(PaymentHelper::OCCUPIED_SQL,'LEAST(p.batas_waktu,ev.tanggal_mulai)>statement_timestamp()::timestamp'),'effective deadline shared');ok(str_contains(PaymentHelper::OCCUPIED_SQL,'t.deleted_at IS NULL'),'soft deleted ticket excluded');
$rows=SpatialHelper::sanitizeGeocodeResults([['lat'=>'-7.9','lon'=>'112.6','display_name'=>' Malang ','type'=>'city'],['latitude'=>0,'longitude'=>0,'label'=>'Null Island'],['lat'=>95,'lon'=>0,'display_name'=>'bad'],['lat'=>0,'lon'=>0,'display_name'=>['bad']],['lat'=>NAN,'lon'=>0,'display_name'=>'bad']]);
ok(count($rows)===2,'geocode invalid rows skipped');ok($rows[0]===['latitude'=>-7.9,'longitude'=>112.6,'label'=>'Malang','type'=>'city'],'provider shape normalized');ok(SpatialHelper::sanitizeGeocodeResults($rows)===$rows,'cache shape normalized');ok(SpatialHelper::sanitizeGeocodeResults([])===[],'empty cache');ok(count(SpatialHelper::sanitizeGeocodeResults(array_fill(0,8,$rows[0])))===5,'result cap');
EnvHelper::load();putenv('APP_ENV=staging');putenv('TIXORA_ENV=staging');putenv('TIXORA_MAP_TILE_URL=https://user:pass@tiles.example.invalid/{z}/{x}/{y}.png');ok(SpatialHelper::tileUrl()==='https://tile.openstreetmap.org/{z}/{x}/{y}.png','tile userinfo rejected');putenv('TIXORA_MAP_TILE_URL=http://tiles.example.invalid/{z}/{x}/{y}.png');ok(SpatialHelper::tileUrl()==='https://tile.openstreetmap.org/{z}/{x}/{y}.png','staging HTTP tile rejected');
$p=tempnam(sys_get_temp_dir(),'tximg');try{file_put_contents($p,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j4ZkAAAAASUVORK5CYII='));ok(UploadHelper::inspectImage($p)==='png','valid PNG');rejects(fn()=>UploadHelper::inspectImage($p,1),'actual byte limit');$u=new UploadHelper(sys_get_temp_dir());rejects(fn()=>$u->uploadFile(['error'=>UPLOAD_ERR_OK,'tmp_name'=>$p]),'non HTTP upload denied');file_put_contents($p,'<html>not image</html>');rejects(fn()=>UploadHelper::inspectImage($p),'non-image rejected');}finally{unlink($p);}rejects(fn()=>UploadHelper::inspectImage($p),'missing file rejected');
class NoTxOptimizationPDO extends PDO {public function __construct(){} public function inTransaction():bool{return false;}}
rejects(fn()=>AccountLifecycleHelper::lockRole(new NoTxOptimizationPDO(),'id',AuthHelper::ROLE_USER),'account lock requires transaction');
echo "TOTAL: $n PASS, $failed FAIL (pure PHP; no DB/browser).\n";exit($failed===0?0:1);
