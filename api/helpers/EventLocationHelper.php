<?php
declare(strict_types=1);

require_once __DIR__ . '/AuthHelper.php';
require_once __DIR__ . '/SpatialHelper.php';
require_once __DIR__ . '/EventAuditHelper.php';
require_once __DIR__ . '/AppLogger.php';

/** Semua penulisan lokasi existing memakai transaksi dan lock acara terlebih dahulu. */
final class EventLocationHelper
{
    public const MIGRATION = '022_event_location_editing.sql';
    public const DIRECT = ['DRAF', 'DITOLAK'];
    public const REVIEW = ['DISETUJUI', 'TERBIT'];

    public static function ready(PDO $db): bool
    {
        static $cache;
        $cache ??= new WeakMap();
        if (!isset($cache[$db])) {
            $stmt = $db->prepare('SELECT EXISTS(SELECT 1 FROM public.schema_migrations WHERE filename=:name)');
            $stmt->execute(['name'=>self::MIGRATION]);
            $cache[$db] = AuthHelper::isDatabaseBooleanTrue($stmt->fetchColumn());
        }
        return $cache[$db];
    }

    public static function requireReady(PDO $db): void
    {
        if (!self::ready($db)) { throw new DomainException('Fitur lokasi belum siap. Administrator perlu menerapkan migration 022.'); }
    }

    public static function uuid(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $id) === 1;
    }

    /** Hanya data lokasi, tanpa mass assignment. */
    public static function snapshot(array $row): array
    {
        return ['nama_tempat'=>(string)$row['nama_tempat'], 'kota'=>(string)$row['kota'],
            'latitude'=>isset($row['latitude']) ? (float)$row['latitude'] : null,
            'longitude'=>isset($row['longitude']) ? (float)$row['longitude'] : null];
    }

    public static function requestSnapshot(array $row, string $prefix): array
    {
        return self::snapshot(['nama_tempat'=>$row[$prefix.'_venue'], 'kota'=>$row[$prefix.'_city'],
            'latitude'=>$row[$prefix.'_lat'], 'longitude'=>$row[$prefix.'_lng']]);
    }

    public static function samePoint(array $a, array $b): bool
    {
        if ($a['latitude'] === null || $b['latitude'] === null) {
            return $a['latitude'] === $b['latitude'] && $a['longitude'] === $b['longitude'];
        }
        return abs($a['latitude']-$b['latitude']) < 0.0000001 && abs($a['longitude']-$b['longitude']) < 0.0000001;
    }

    public static function sameLocation(array $a, array $b): bool
    {
        return $a['nama_tempat'] === $b['nama_tempat'] && $a['kota'] === $b['kota'] && self::samePoint($a,$b);
    }

    private static function text(mixed $value, int $max, string $label, bool $allowEmpty=false): string
    {
        if (!is_string($value) || preg_match('//u',$value)!==1 || str_contains($value,"\0")) {
            throw new DomainException($label.' tidak valid.');
        }
        $s=trim($value);
        if ((!$allowEmpty && $s==='') || preg_match_all('/./us',$s)>$max) { throw new DomainException($label.' wajib diisi (maksimal '.$max.' karakter).'); }
        return $s;
    }

    /** Legacy partial API may omit location keys. Missing keys are not a request to clear. */
    public static function candidate(array $old, array $input, bool $allowIncompleteDraft=false): array
    {
        $name=self::text($input['nama_tempat'] ?? $input['namaTempat'] ?? $old['nama_tempat'],255,'Nama tempat',$allowIncompleteDraft);
        $city=self::text($input['kota'] ?? $old['kota'],100,'Kota',$allowIncompleteDraft);
        foreach (['nama_tempat','namaTempat','kota','latitude','longitude'] as $key) {
            if (array_key_exists($key,$input) && $input[$key]===null) { throw new DomainException('Nilai lokasi tidak boleh NULL.'); }
        }
        $coordinatesChanged=array_key_exists('latitude',$input) || array_key_exists('longitude',$input);
        try {
            $point=$coordinatesChanged ? SpatialHelper::parseCoordinates($input['latitude'] ?? '',$input['longitude'] ?? '') :
                ($old['latitude']===null ? null : ['latitude'=>$old['latitude'],'longitude'=>$old['longitude']]);
        } catch (InvalidArgumentException $e) { throw new DomainException($e->getMessage()); }
        $next=['nama_tempat'=>$name,'kota'=>$city,'latitude'=>$point['latitude'] ?? null,'longitude'=>$point['longitude'] ?? null];
        if (self::samePoint($old,$next)) { $next['latitude']=$old['latitude']; $next['longitude']=$old['longitude']; }
        if (self::sameLocation($old,$next)) { return $next; }
        if ($next['latitude']===null && ($old['latitude']!==null || !$allowIncompleteDraft)) {
            throw new DomainException('Tentukan titik lokasi baru. Titik yang sudah ada tidak boleh dihapus.');
        }
        if ($next['latitude']!==null && ($name==='' || $city==='')) { throw new DomainException('Isi nama tempat dan kota untuk titik lokasi.'); }
        if ($next['latitude']!==null && self::samePoint($old,$next) && ($input['confirm_same_point'] ?? null)!=='1' && ($input['confirm_same_point'] ?? null)!==true) {
            throw new DomainException('Nama tempat/kota berubah tetapi titik sama. Pilih titik baru atau konfirmasi bahwa ini hanya koreksi teks pada venue yang sama.');
        }
        return $next;
    }

    /** Re-read while holding event lock. Time is wall clock, not transaction start time. */
    public static function event(PDO $db, string $id, ?string $owner=null, bool $lock=false, bool $includeDeleted=false): array
    {
        self::requireReady($db);
        if (!self::uuid($id)) { throw new DomainException('Acara tidak ditemukan.'); }
        if ($lock && !$db->inTransaction()) { throw new LogicException('Lock memerlukan transaksi.'); }
        $sql='SELECT e.*, ST_Y(e.location::geometry) AS latitude, ST_X(e.location::geometry) AS longitude FROM events e WHERE e.id=:id';
        if (!$includeDeleted) { $sql.=' AND e.deleted_at IS NULL'; }
        $params=['id'=>$id];
        if ($owner!==null) { $sql.=' AND e.owner_id=:owner'; $params['owner']=$owner; }
        $stmt=$db->prepare($sql.($lock?' FOR UPDATE OF e':'')); $stmt->execute($params);
        $event=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$event) { throw new DomainException('Acara tidak ditemukan atau akses ditolak.'); }
        // Separate statement AFTER lock acquisition: sees concurrent committed check-in.
        $stmt=$db->prepare("SELECT CASE WHEN tanggal_mulai <= clock_timestamp()::timestamp AND NOT (status_verifikasi='DRAF' AND tanggal_mulai=tanggal_selesai) THEN 1 ELSE 0 END AS started,
            CASE WHEN EXISTS(SELECT 1 FROM ticket_checkin_logs l WHERE l.event_id=e.id) OR EXISTS(SELECT 1 FROM tickets t WHERE t.event_id=e.id AND (t.status_tiket='SUDAH_PAKAI' OR t.status_kehadiran IS TRUE)) THEN 1 ELSE 0 END AS checked_in
            FROM events e WHERE e.id=:id");
        $stmt->execute(['id'=>$id]);
        $eligibility=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$eligibility) { throw new DomainException('Acara tidak ditemukan atau akses ditolak.'); }
        return $event+$eligibility;
    }

    public static function blocked(array $event): ?string
    {
        if ($event['deleted_at']!==null) { return 'Acara telah dihapus.'; }
        if (!in_array($event['status_verifikasi'],array_merge(self::DIRECT,self::REVIEW),true)) {
            return $event['status_verifikasi']==='MENUNGGU_TINJAUAN' ? 'Tarik pengajuan acara sebelum mengedit lokasi.' : 'Status acara tidak mengizinkan perubahan lokasi.';
        }
        if ((int)$event['checked_in']===1) { return 'Acara sudah memiliki riwayat check-in.'; }
        if ((int)$event['started']===1) { return 'Acara sudah memasuki waktu mulai.'; }
        return null;
    }

    public static function checkActor(PDO $db, string $id, string $role, bool $lock=true): void
    {
        if ($lock) {
            require_once __DIR__.'/AccountLifecycleHelper.php';
            $fingerprint=PHP_SAPI!=='cli' && (string)($_SESSION['user']['id']??'')===$id ? (string)($_SESSION['auth_fingerprint']??'') : null;
            AccountLifecycleHelper::lockRole($db,$id,$role,false,$fingerprint);
            return;
        }
        $stmt=$db->prepare('SELECT role_id,is_active,status_pengajuan,deleted_at FROM users WHERE id=:id');
        $stmt->execute(['id'=>$id]); $row=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['role_id']!==$role || !AuthHelper::isDatabaseBooleanTrue($row['is_active']) || $row['deleted_at']!==null
            || ($role===AuthHelper::ROLE_EVENT_OWNER && $row['status_pengajuan']!=='DISETUJUI')) {
            throw new DomainException('Akun tidak aktif atau tidak memiliki kewenangan untuk mengubah lokasi.');
        }
    }

    public static function checkRevision(array $event, mixed $revision): void
    {
        if ((!is_string($revision) && !is_int($revision)) || (string)$revision!==(string)$event['location_revision']) {
            throw new DomainException('Data lokasi/status/jadwal berubah. Muat ulang halaman sebelum melanjutkan.');
        }
    }

    private static function apply(PDO $db,array $event,array $next): void
    {
        // Recheck clock in UPDATE itself; status, owner and check-ins remain stable under event lock.
        $sql="UPDATE events SET nama_tempat=:venue,kota=:city,location=".SpatialHelper::pointSql().",updated_at=CURRENT_TIMESTAMP
              WHERE id=:id AND location_revision=:rev AND deleted_at IS NULL
                AND (tanggal_mulai>clock_timestamp()::timestamp OR (status_verifikasi='DRAF' AND tanggal_mulai=tanggal_selesai))";
        $stmt=$db->prepare($sql);
        $stmt->execute(['venue'=>$next['nama_tempat'],'city'=>$next['kota'],'has_location'=>$next['latitude']!==null?1:0,
            'latitude'=>$next['latitude'],'longitude'=>$next['longitude'],'id'=>$event['id'],'rev'=>$event['location_revision']]);
        if ($stmt->rowCount()!==1) { throw new DomainException('Lokasi tidak dapat disimpan karena acara berubah atau telah dimulai.'); }
    }

    private static function audit(PDO $db,array $event,string $actor,string $role,string $action,array $old,array $next,string $reason,?string $requestId=null,?string $note=null): void
    {
        EventAuditHelper::record($db,$event['id'],$actor,$action,'event_location',$requestId ?? $event['id'],[
            'actor_role'=>$role===AuthHelper::ROLE_ADMIN?'ADMIN':'EVENT_OWNER','before'=>$old,'after'=>$next,
            'reason'=>$reason,'request_id'=>$requestId,'decision_note'=>$note,'event_status'=>$event['status_verifikasi']]);
    }

    /** Called inside existing API/wizard transaction. Only location fields are written here. */
    public static function updateDraft(PDO $db,string $eventId,string $owner,array $input,mixed $revision,bool $allowIncompleteDraft=false,bool $legacyApi=false): bool
    {
        $event=self::event($db,$eventId,$owner,true); self::checkActor($db,$owner,AuthHelper::ROLE_EVENT_OWNER);
        if (!$legacyApi || $revision!==null) { self::checkRevision($event,$revision); }
        if (!in_array($event['status_verifikasi'],self::DIRECT,true)) { throw new DomainException('Acara harus berupa draf atau ditolak untuk edit langsung.'); }
        $old=self::snapshot($event); $next=self::candidate($old,$input,$allowIncompleteDraft);
        if (self::sameLocation($old,$next)) { return false; }
        self::checkRevision($event,$revision); // Actual changes always require an optimistic concurrency token.
        if ($blocked=self::blocked($event)) { throw new DomainException($blocked); }
        $pending=$db->prepare("SELECT 1 FROM event_location_requests WHERE event_id=:id AND status='MENUNGGU'");
        $pending->execute(['id'=>$eventId]);
        if ($pending->fetchColumn()) { throw new DomainException('Tarik pengajuan lokasi yang masih menunggu sebelum mengubah lokasi.'); }
        $reason=self::text($input['reason'] ?? 'Pembaruan lokasi draf melalui informasi acara.',1000,'Alasan');
        self::apply($db,$event,$next);
        self::audit($db,$event,$owner,AuthHelper::ROLE_EVENT_OWNER,'location.applied',$old,$next,$reason);
        return true;
    }

    /** New owner form: either direct update or moderated request, never change other fields. */
    public static function submit(PDO $db,string $eventId,string $owner,array $input): string
    {
        $db->beginTransaction();
        try {
            $event=self::event($db,$eventId,$owner,true); self::checkActor($db,$owner,AuthHelper::ROLE_EVENT_OWNER);
            self::checkRevision($event,$input['location_revision'] ?? null);
            if ($blocked=self::blocked($event)) { throw new DomainException($blocked); }
            foreach (['nama_tempat','kota','latitude','longitude'] as $k) {
                if (!array_key_exists($k,$input)) { throw new DomainException('Form lokasi tidak lengkap.'); }
            }
            $old=self::snapshot($event); $next=self::candidate($old,$input);
            if (self::sameLocation($old,$next)) { $db->commit(); return 'unchanged'; }
            $reason=self::text($input['reason'] ?? '',1000,'Alasan perubahan');
            $pending=$db->prepare("SELECT id FROM event_location_requests WHERE event_id=:id AND status='MENUNGGU'");
            $pending->execute(['id'=>$eventId]);
            if ($pending->fetchColumn()) { throw new DomainException('Masih ada pengajuan lokasi menunggu. Tarik pengajuan terlebih dahulu.'); }
            if (in_array($event['status_verifikasi'],self::DIRECT,true)) {
                self::apply($db,$event,$next);
                self::audit($db,$event,$owner,AuthHelper::ROLE_EVENT_OWNER,'location.applied',$old,$next,$reason);
                $db->commit(); return 'saved';
            }
            $stmt=$db->prepare('INSERT INTO event_location_requests(event_id,owner_id,base_revision,old_venue,old_city,old_lat,old_lng,new_venue,new_city,new_lat,new_lng,reason)
                SELECT e.id,:owner,:rev,:ov,:oc,:ola,:olo,:nv,:nc,:nla,:nlo,:reason FROM events e WHERE e.id=:event AND e.tanggal_mulai>clock_timestamp()::timestamp RETURNING id');
            $stmt->execute(['event'=>$eventId,'owner'=>$owner,'rev'=>$event['location_revision'],'ov'=>$old['nama_tempat'],'oc'=>$old['kota'],'ola'=>$old['latitude'],'olo'=>$old['longitude'],
                'nv'=>$next['nama_tempat'],'nc'=>$next['kota'],'nla'=>$next['latitude'],'nlo'=>$next['longitude'],'reason'=>$reason]);
            $req=$stmt->fetchColumn();
            if ($req===false) { throw new DomainException('Acara sudah memasuki waktu mulai.'); }
            $req=(string)$req;
            self::audit($db,$event,$owner,AuthHelper::ROLE_EVENT_OWNER,'location.requested',$old,$next,$reason,$req);
            $db->commit(); return 'requested';
        } catch (Throwable $e) { if ($db->inTransaction()) {$db->rollBack();} throw $e; }
    }

    public static function approvalBlocked(array $event,array $request): ?string
    {
        if ($request['status']!=='MENUNGGU') { return 'Pengajuan telah diproses.'; }
        if (!in_array($event['status_verifikasi'],self::REVIEW,true)) { return 'Status acara telah berubah; tolak atau tarik pengajuan.'; }
        if ($blocked=self::blocked($event)) { return $blocked; }
        if ((string)$event['location_revision']!==(string)$request['base_revision'] || $event['owner_id']!==$request['owner_id'] || !self::sameLocation(self::snapshot($event),self::requestSnapshot($request,'old'))) {
            return 'Lokasi resmi, jadwal atau status sudah berubah. Tolak pengajuan dan minta pengajuan baru.';
        }
        return null;
    }

    /** All decisions use event -> request lock order, including rejection/withdrawal. */
    public static function decide(PDO $db,string $requestId,string $actor,string $role,string $decision,mixed $note,?string $ownerEvent=null): void
    {
        self::requireReady($db);
        if (!self::uuid($requestId) || !in_array($decision,['DISETUJUI','DITOLAK','DITARIK'],true)
            || ($decision==='DITARIK' ? $role!==AuthHelper::ROLE_EVENT_OWNER : $role!==AuthHelper::ROLE_ADMIN)) { throw new DomainException('Tindakan tidak diizinkan.'); }
        $db->beginTransaction();
        try {
            $stmt=$db->prepare('SELECT event_id FROM event_location_requests WHERE id=:id'); $stmt->execute(['id'=>$requestId]);
            $eventId=$stmt->fetchColumn();
            if (!$eventId || ($ownerEvent!==null && $eventId!==$ownerEvent)) { throw new DomainException('Pengajuan tidak ditemukan.'); }
            $event=self::event($db,(string)$eventId,$role===AuthHelper::ROLE_EVENT_OWNER?$actor:null,true,$decision==='DITOLAK');
            self::checkActor($db,$actor,$role);
            $stmt=$db->prepare('SELECT * FROM event_location_requests WHERE id=:id AND event_id=:event FOR UPDATE');
            $stmt->execute(['id'=>$requestId,'event'=>$eventId]); $req=$stmt->fetch(PDO::FETCH_ASSOC);
            if (!$req || $req['status']!=='MENUNGGU' || ($decision==='DITARIK' && $req['owner_id']!==$actor)) { throw new DomainException('Pengajuan sudah diproses atau akses ditolak.'); }
            $old=self::requestSnapshot($req,'old'); $next=self::requestSnapshot($req,'new');
            $cleanNote=$decision==='DITOLAK' ? self::text($note,1000,'Alasan penolakan') : null;
            if ($decision==='DISETUJUI') {
                self::checkActor($db,$req['owner_id'],AuthHelper::ROLE_EVENT_OWNER);
                if ($blocked=self::approvalBlocked($event,$req)) { throw new DomainException($blocked); }
                self::apply($db,$event,$next);
            }
            $stmt=$db->prepare("UPDATE event_location_requests SET status=:status,resolved_by=:actor,resolved_at=clock_timestamp(),decision_note=:note WHERE id=:id AND status='MENUNGGU'");
            $stmt->execute(['status'=>$decision,'actor'=>$actor,'note'=>$cleanNote,'id'=>$requestId]);
            if ($stmt->rowCount()!==1) { throw new DomainException('Pengajuan telah diproses.'); }
            self::audit($db,$event,$actor,$role,match($decision){'DISETUJUI'=>'location.approved','DITOLAK'=>'location.rejected',default=>'location.withdrawn'},$old,$next,$req['reason'],$requestId,$cleanNote);
            if ($decision==='DISETUJUI') { self::audit($db,$event,$actor,$role,'location.applied',$old,$next,$req['reason'],$requestId); }
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) {$db->rollBack();} throw $e; }
    }

    /** SQL fragment for SELECT where events is aliased e. Same statement = same MVCC snapshot. */
    public static function approvedAtSql(PDO $db): string
    {
        return self::ready($db)
            ? "(SELECT MAX(r.resolved_at) FROM event_location_requests r WHERE r.event_id=e.id AND r.status='DISETUJUI' AND r.new_venue=e.nama_tempat AND r.new_city=e.kota AND ABS(r.new_lat-ST_Y(e.location::geometry))<0.0000001 AND ABS(r.new_lng-ST_X(e.location::geometry))<0.0000001) AS location_changed_at"
            : 'NULL AS location_changed_at';
    }
}
