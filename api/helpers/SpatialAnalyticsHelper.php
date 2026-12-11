<?php
declare(strict_types=1);
require_once __DIR__.'/HeatmapAnalyticsCore.php';
require_once __DIR__.'/PaymentHelper.php';
require_once __DIR__.'/SchemaHelper.php';

/** Admin-only read model. The controller must authorize before calling. */
final class SpatialAnalyticsHelper
{
    public const LIMIT=2000;
    /** Session-local limiter; no rate_limits table write for analytics. */
    public static function allowRequest(array &$session,int $now):bool
    {
        $key='spatial_admin_analytics_requests';
        $previous=is_array($session[$key]??null)?$session[$key]:[];
        $recent=array_values(array_filter($previous,static fn($t)=>is_int($t)&&$t>$now-60&&$t<=$now));
        if(count($recent)>=30){$session[$key]=array_slice($recent,-30);return false;}
        $recent[]=$now;$session[$key]=$recent;return true;
    }
    public static function filters(array $input): array
    {
        $extra=[];
        foreach(['search','organizer','statuses'] as $key){if(array_key_exists($key,$input)){$extra[$key]=$input[$key];unset($input[$key]);}}
        $f=HeatmapAnalyticsCore::filters($input);
        foreach(['search','organizer'] as $key){$v=$extra[$key]??'';if(!is_string($v)||strlen($v)>255||!preg_match('//u',$v)||preg_match('/[\x00-\x1f\x7f]/',$v))throw new InvalidArgumentException('Filter teks tidak valid.');$f[$key]=trim($v);}
        $statuses=$extra['statuses']??null;
        if($statuses!==null){
            if(!is_string($statuses)||$f['status']!==null)throw new InvalidArgumentException('Gunakan satu filter status.');
            $list=$statuses===''?[]:explode(',',$statuses);
            if(count($list)>7||array_diff($list,HeatmapAnalyticsCore::STATUSES)||count(array_unique($list))!==count($list))throw new InvalidArgumentException('Status tidak valid.');
            $f['statuses']=$list;
        }else $f['statuses']=$f['status']===null?HeatmapAnalyticsCore::STATUSES:[$f['status']];
        return $f;
    }
    public static function query(array $f): array
    {
        $where=['e.deleted_at IS NULL'];$params=[];
        if(!$f['statuses'])$where[]='FALSE';
        else{$slots=[];foreach($f['statuses'] as $i=>$s){$key='status'.$i;$slots[]=':'.$key;$params[$key]=$s;}$where[]='e.status_verifikasi IN ('.implode(',',$slots).')';}
        foreach(['from'=>'e.tanggal_mulai >= CAST(:from AS date)','to'=>"e.tanggal_mulai < CAST(:to AS date) + INTERVAL '1 day'",'owner_id'=>'e.owner_id = CAST(:owner_id AS uuid)','category'=>'LOWER(BTRIM(e.kategori))=LOWER(:category)','city'=>'LOWER(BTRIM(e.kota))=LOWER(:city)'] as $key=>$clause){if($f[$key]!==null){$where[]=$clause;$params[$key]=$f[$key];}}
        $org="COALESCE(NULLIF(e.nama_penyelenggara,''),u.nama)";
        foreach(['search'=>"concat_ws(' ',e.judul_event,e.nama_tempat,e.kota,$org)",'organizer'=>$org] as $key=>$expr){if($f[$key]!==''){$where[]="strpos(LOWER($expr), LOWER(:$key))>0";$params[$key]=$f[$key];}}
        $occupied=PaymentHelper::OCCUPIED_SQL;
        $confirmed="t.deleted_at IS NULL AND t.status_tiket IN ('AKTIF','SUDAH_PAKAI')";
        $present="$confirmed AND t.status_tiket='SUDAH_PAKAI' AND t.status_kehadiran IS TRUE";
        $audit='EXISTS (SELECT 1 FROM ticket_checkin_logs l WHERE l.ticket_id=t.id AND l.event_id=t.event_id AND l.participant_id=t.user_id AND l.checked_in_at>=t.waktu_daftar)';
        // Existing unique payment/ticket and check-in constraints prevent fanout; DISTINCT users protects counts.
        $sql="WITH ev AS MATERIALIZED (
          SELECT e.id,e.judul_event AS title,e.nama_tempat AS venue,e.kota AS city,e.kategori AS category,e.status_verifikasi AS status,e.tanggal_mulai,e.tanggal_mulai AS starts_at,e.kuota AS capacity,$org AS organizer,e.owner_id,
          ST_Y(e.location::geometry) AS lat,ST_X(e.location::geometry) AS lng
          FROM events e JOIN users u ON u.id=e.owner_id WHERE ".implode(' AND ',$where)."
          ORDER BY e.tanggal_mulai DESC,e.id DESC LIMIT ".(self::LIMIT+1)."
        ), counts AS (
          SELECT ev.id,COUNT(DISTINCT t.user_id) FILTER (WHERE $confirmed) AS participants,
          COUNT(DISTINCT t.user_id) FILTER (WHERE $occupied) AS occupied,
          COUNT(DISTINCT t.user_id) FILTER (WHERE $present AND $audit) AS attendance,
          COUNT(DISTINCT t.user_id) FILTER (WHERE $present AND NOT $audit) AS attendance_unverified
          FROM ev JOIN tickets t ON t.event_id=ev.id LEFT JOIN payments p ON p.ticket_id=t.id AND p.user_id=t.user_id GROUP BY ev.id
        ) SELECT ev.id::text AS id,title,venue,city,category,status,starts_at,capacity,organizer,lat,lng,
          COALESCE(c.participants,0) AS participants,COALESCE(c.occupied,0) AS occupied,COALESCE(c.attendance,0) AS attendance,COALESCE(c.attendance_unverified,0) AS attendance_unverified
          FROM ev LEFT JOIN counts c ON c.id=ev.id ORDER BY starts_at DESC,ev.id DESC";
        return [$sql,$params];
    }
    public static function fromRows(array $rows): array
    {
        if(count($rows)>self::LIMIT)throw new LengthException('Hasil melebihi 2.000 acara. Persempit periode atau filter.');
        $a=HeatmapAnalyticsCore::aggregate($rows);$items=[];$labels=[];$cities=[];$statusCounts=[];
        foreach($rows as $r){
            $statusCounts[$r['status']]=($statusCounts[$r['status']]??0)+1;
            $city=trim((string)$r['city']);$city=$city===''?'Tidak diketahui':$city;$cities[$city][]=$r;
            $single=HeatmapAnalyticsCore::aggregate([$r]);
            if(!$single['summary']['mapped_events'])continue;
            $g=$single['locations'][0];$lat=$g['lat'];$lng=$g['lng'];$key=bin2hex(pack('dd',$lat,$lng));
            $label=trim((string)$r['venue']);if($label==='')$label='Titik lokasi';
            $labels[$key][$label]=true;
            $items[]=['id'=>$r['id'],'title'=>(string)$r['title'],'venue'=>(string)$r['venue'],'city'=>(string)$r['city'],'category'=>(string)$r['category'],'status'=>$r['status'],'date'=>(string)$r['starts_at'],'organizer'=>(string)$r['organizer'],'lat'=>$lat,'lng'=>$lng,'metrics'=>$g['metrics']];
        }
        foreach($a['locations'] as &$g){$names=array_keys($labels[bin2hex(pack('dd',$g['lat'],$g['lng']))]??[]);sort($names,SORT_STRING);$g['label']=implode(' / ',array_slice($names,0,3)).(count($names)>3?' (+'.(count($names)-3).')':'');}unset($g);
        $cityRows=[];foreach($cities as $name=>$rs)$cityRows[]=['label'=>(string)$name,'metrics'=>HeatmapAnalyticsCore::aggregate($rs)['summary']];
        $a['items']=$items;$a['cities']=$cityRows;$a['status_counts']=$statusCounts;$a['limit']=self::LIMIT;
        $a['unmapped_pending']=[];$a['unmapped_pending_total']=0;foreach($rows as $r){if($r['status']==='MENUNGGU_TINJAUAN'&&!HeatmapAnalyticsCore::aggregate([$r])['summary']['mapped_events']){++$a['unmapped_pending_total'];if(count($a['unmapped_pending'])<50)$a['unmapped_pending'][]=['id'=>$r['id'],'title'=>(string)$r['title'],'city'=>(string)$r['city'],'organizer'=>(string)$r['organizer']];}}
        return $a;
    }
    public static function load(PDO $db,array $f):array
    {
        SchemaHelper::requireCurrent($db);
        [$sql,$params]=self::query($f);
        $db->beginTransaction();
        try{$db->exec('SET TRANSACTION READ ONLY');$db->exec("SET LOCAL statement_timeout='8s'");$q=$db->prepare($sql);$q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$db->commit();return self::fromRows($rows);}
        catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
}
