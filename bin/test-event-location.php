<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../api/helpers/EventLocationHelper.php';

$pass=0;
function verify(bool $ok,string $label): void {
    global $pass;
    if (!$ok) { throw new RuntimeException('FAIL: '.$label); }
    $pass++; echo "PASS: $label\n";
}
function rejects(callable $call,string $label): void {
    try { $call(); } catch (DomainException $e) { verify(true,$label); return; }
    verify(false,$label);
}
$old=['nama_tempat'=>'Gedung AH','kota'=>'Malang','latitude'=>-7.9461,'longitude'=>112.6151];
$legacy=['nama_tempat'=>'Gedung AH','kota'=>'Malang','latitude'=>null,'longitude'=>null];
verify(EventLocationHelper::sameLocation($old,EventLocationHelper::candidate($old,[])), 'partial/no-op preserves point');
verify(EventLocationHelper::sameLocation($old,EventLocationHelper::candidate($old,['latitude'=>'-7.9461000','longitude'=>'112.6151000'])), 'numeric string same point');
verify(EventLocationHelper::candidate($old,['nama_tempat'=>'Aula','latitude'=>'-7.9452','longitude'=>'112.6142'])===['nama_tempat'=>'Aula','kota'=>'Malang','latitude'=>-7.9452,'longitude'=>112.6142], 'new venue and point');
rejects(fn()=>EventLocationHelper::candidate($old,['nama_tempat'=>'Aula']), 'text change without new point or confirmation');
verify(EventLocationHelper::candidate($old,['nama_tempat'=>'Gedung A.H.','confirm_same_point'=>'1'])['latitude']===$old['latitude'], 'explicit spelling correction retains exact point');
rejects(fn()=>EventLocationHelper::candidate($old,['latitude'=>'','longitude'=>'']), 'cannot clear existing point');
verify(EventLocationHelper::sameLocation($legacy,EventLocationHelper::candidate($legacy,[])), 'legacy without coordinates stays null on no-op');
verify(EventLocationHelper::candidate($legacy,['latitude'=>'-7.94','longitude'=>'112.61'])['latitude']===-7.94,'legacy can add point');
rejects(fn()=>EventLocationHelper::candidate($legacy,['nama_tempat'=>'Aula']), 'legacy changed text requires point in location form');
verify(EventLocationHelper::candidate($legacy,['nama_tempat'=>'Aula'],true)['latitude']===null,'incomplete draft wizard remains optional');
foreach ([['latitude'=>91,'longitude'=>112],['latitude'=>-91,'longitude'=>112],['latitude'=>0,'longitude'=>181],['latitude'=>0,'longitude'=>-181],['latitude'=>'NaN','longitude'=>1],['latitude'=>'1e309','longitude'=>1],['latitude'=>true,'longitude'=>1],['latitude'=>[], 'longitude'=>1],['latitude'=>null,'longitude'=>1],['latitude'=>'-7.9'],['latitude'=>'foo','longitude'=>112],['nama_tempat'=>[]],['kota'=>null],['kota'=>' '],['kota'=>str_repeat('a',101)],['nama_tempat'=>"a\0b"],['nama_tempat'=>str_repeat('é',256)]] as $i=>$input) {
    rejects(fn()=>EventLocationHelper::candidate($old,$input),'invalid input '.($i+1));
}
verify(EventLocationHelper::candidate($old,['latitude'=>90,'longitude'=>180])['longitude']===180.0,'valid geographic boundaries');
$event=$old+['id'=>'test','owner_id'=>'owner','location_revision'=>5,'status_verifikasi'=>'TERBIT','deleted_at'=>null,'checked_in'=>0,'started'=>0];
foreach (['DRAF','DITOLAK','DISETUJUI','TERBIT'] as $status) {
    verify(EventLocationHelper::blocked(array_replace($event,['status_verifikasi'=>$status]))===null,'eligible '.$status);
}
foreach (['MENUNGGU_TINJAUAN','SELESAI','BATAL'] as $status) {
    verify(EventLocationHelper::blocked(array_replace($event,['status_verifikasi'=>$status]))!==null,'blocked '.$status);
}
verify(EventLocationHelper::blocked(array_replace($event,['started'=>1]))!==null,'started blocked');
verify(EventLocationHelper::blocked(array_replace($event,['checked_in'=>1]))!==null,'check-in blocked');
verify(EventLocationHelper::blocked(array_replace($event,['deleted_at'=>'now']))!==null,'soft-delete blocked');
EventLocationHelper::checkRevision($event,'5'); verify(true,'matching revision');
rejects(fn()=>EventLocationHelper::checkRevision($event,'4'),'stale revision');
rejects(fn()=>EventLocationHelper::checkRevision($event,[]),'malformed revision');
rejects(fn()=>EventLocationHelper::checkRevision($event,null),'missing revision');
$request=['status'=>'MENUNGGU','owner_id'=>'owner','base_revision'=>5,'old_venue'=>'Gedung AH','old_city'=>'Malang','old_lat'=>-7.9461,'old_lng'=>112.6151];
verify(EventLocationHelper::approvalBlocked($event,$request)===null,'valid pending approval');
verify(EventLocationHelper::approvalBlocked(array_replace($event,['status_verifikasi'=>'DISETUJUI']),$request)===null,'approved event eligible');
verify(EventLocationHelper::approvalBlocked(array_replace($event,['location_revision'=>6]),$request)!==null,'stale request');
verify(EventLocationHelper::approvalBlocked(array_replace($event,['nama_tempat'=>'Changed']),$request)!==null,'official snapshot conflict');
verify(EventLocationHelper::approvalBlocked(array_replace($event,['owner_id'=>'other']),$request)!==null,'owner conflict');
verify(EventLocationHelper::approvalBlocked(array_replace($event,['status_verifikasi'=>'DRAF']),$request)!==null,'workflow conflict');
verify(EventLocationHelper::approvalBlocked(array_replace($event,['started'=>1]),$request)!==null,'late approval blocked');
verify(EventLocationHelper::approvalBlocked(array_replace($event,['checked_in'=>1]),$request)!==null,'approval after check-in blocked');
verify(EventLocationHelper::approvalBlocked($event,array_replace($request,['status'=>'DISETUJUI']))!==null,'repeat approval blocked');
verify(EventLocationHelper::uuid('01234567-89ab-cdef-0123-456789abcdef') && !EventLocationHelper::uuid('wrong') && !EventLocationHelper::uuid([]),'UUID format');
$geo=SpatialHelper::toFeatureCollection([['id'=>'test','latitude'=>-7.94,'longitude'=>112.61]]);
verify($geo['features'][0]['geometry']['coordinates']===[112.61,-7.94],'GeoJSON longitude before latitude');
echo "TOTAL: $pass PASS (pure PHP rules; no database/browser).\n";
