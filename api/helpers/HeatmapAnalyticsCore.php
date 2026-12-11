<?php
declare(strict_types=1);

/** Independent analytics core. Not a route; callers must authorize and scope rows in SQL first. */
final class HeatmapAnalyticsCore
{
    public const MODES=['events','participants','occupancy','attendance'];
    public const STATUSES=['DRAF','MENUNGGU_TINJAUAN','DISETUJUI','TERBIT','DITOLAK','SELESAI','BATAL'];

    public static function filters(array $input): array
    {
        $keys=['mode','from','to','status','category','owner_id','city'];
        if(array_diff(array_keys($input),$keys)) throw new InvalidArgumentException('Filter tidak dikenal.');
        $mode=$input['mode']??'events';
        if(!is_string($mode)||!in_array($mode,self::MODES,true)) throw new InvalidArgumentException('Indikator tidak valid.');
        $out=['mode'=>$mode];
        foreach(['from','to'] as $key){
            $v=$input[$key]??'';
            if(!is_string($v))throw new InvalidArgumentException('Tanggal tidak valid.');
            if($v===''){$out[$key]=null;continue;}
            if(!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$v))throw new InvalidArgumentException('Tanggal tidak valid.');
            $d=DateTimeImmutable::createFromFormat('!Y-m-d',$v,new DateTimeZone('Asia/Jakarta'));
            if(!$d||$d->format('Y-m-d')!==$v||$v<'1900-01-01'||$v>'2099-12-31')throw new InvalidArgumentException('Tanggal tidak valid.');
            $out[$key]=$v;
        }
        if($out['from']!==null&&$out['to']!==null&&$out['from']>$out['to'])throw new InvalidArgumentException('Rentang tanggal terbalik.');
        $status=$input['status']??'';
        if(!is_string($status)||($status!==''&&!in_array($status,self::STATUSES,true)))throw new InvalidArgumentException('Status tidak valid.');
        $out['status']=$status===''?null:$status;
        $id=$input['owner_id']??'';
        if(!is_string($id)||($id!==''&&!preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD',$id)))throw new InvalidArgumentException('Organisasi tidak valid.');
        $out['owner_id']=$id===''?null:strtolower($id);
        foreach(['category','city'] as $key){
            $v=$input[$key]??'';
            if(!is_string($v)||strlen($v)>255||!preg_match('//u',$v)||preg_match('/[\x00-\x1f\x7f]/',$v))throw new InvalidArgumentException('Filter teks tidak valid.');
            $out[$key]=trim($v)===''?null:trim($v);
        }
        return $out;
    }

    private static function countValue(mixed $v):int
    {
        if(is_int($v)&&$v>=0)return $v;
        if(is_string($v)&&preg_match('/^(0|[1-9][0-9]{0,14})$/D',$v))return (int)$v;
        throw new InvalidArgumentException('Hitungan harus integer nonnegatif.');
    }
    private static function point(mixed $lat,mixed $lng):?array
    {
        if(!is_numeric($lat)||!is_numeric($lng))return null;
        $a=(float)$lat;$b=(float)$lng;
        if(!is_finite($a)||!is_finite($b)||abs($a)>90||abs($b)>180)return null;
        // Exact numerical coordinate groups (no rounding to pretend nearby venues are identical).
        $a=$a==0.0?0.0:$a;$b=$b==0.0?0.0:($b==180.0?-180.0:$b);
        return [$a,$b];
    }
    private static function blank():array
    {
        return ['events'=>0,'participants'=>0,'occupied'=>0,'attendance'=>0,'capacity'=>0,'occupancy_seats'=>0,'capacity_unavailable'=>0,'over_capacity_events'=>0,'attendance_unverified'=>0];
    }
    private static function add(array &$a,array $m):void
    {foreach($m as $k=>$v)$a[$k]+=$v;}
    private static function finish(array $a):array
    {
        $a['occupancy']=$a['capacity']>0?100*$a['occupancy_seats']/$a['capacity']:null;
        return $a;
    }

    /**
     * Input: one already authorized and filtered aggregate row per event, including unmapped events.
     * Required: id, lat/lng (nullable), participants, occupied, attendance, capacity (nullable),
     * attendance_unverified (optional, ticket used but no matching audit). Counts derived server-side,
     * NEVER from arbitrary request data. Do not call with a truncated dataset and label it as global.
     */
    public static function aggregate(iterable $rows):array
    {
        $seen=[];$groups=[];$all=self::blank();$mapped=self::blank();$unmapped=0;
        foreach($rows as $r){
            if(!is_array($r)||!isset($r['id'])||!is_string($r['id'])||$r['id']==='')throw new InvalidArgumentException('ID acara tidak valid.');
            if(isset($seen[$r['id']]))throw new InvalidArgumentException('Agregat acara ganda.');
            $seen[$r['id']]=true;
            $p=self::countValue($r['participants']??null);$o=self::countValue($r['occupied']??null);$h=self::countValue($r['attendance']??null);
            if($h>$p||$p>$o)throw new InvalidArgumentException('Hitungan peserta, kehadiran, atau kursi tidak konsisten.');
            $c=($r['capacity']??null)===null?0:self::countValue($r['capacity']);
            $m=['events'=>1,'participants'=>$p,'occupied'=>$o,'attendance'=>$h,'capacity'=>$c,'occupancy_seats'=>$c>0?$o:0,'capacity_unavailable'=>$c===0?1:0,'over_capacity_events'=>$c>0&&$o>$c?1:0,'attendance_unverified'=>self::countValue($r['attendance_unverified']??0)];
            self::add($all,$m);
            $pt=self::point($r['lat']??null,$r['lng']??null);
            if($pt===null){++$unmapped;continue;}
            self::add($mapped,$m);
            $key=bin2hex(pack('dd',$pt[0],$pt[1]));
            if(!isset($groups[$key]))$groups[$key]=['lat'=>$pt[0],'lng'=>$pt[1],'metrics'=>self::blank()];
            self::add($groups[$key]['metrics'],$m);
        }
        $locations=[];
        foreach($groups as $g){$g['metrics']=self::finish($g['metrics']);$locations[]=$g;}
        usort($locations,static fn($a,$b)=>[$a['lat'],$a['lng']]<=>[$b['lat'],$b['lng']]);
        return ['summary'=>self::finish($all)+['mapped_events'=>$mapped['events'],'unmapped_events'=>$unmapped,'unique_coordinate_groups'=>count($locations)],'mapped_summary'=>self::finish($mapped),'locations'=>$locations];
    }
}
