-- Jalankan UTUH melalui Execute SQL Script DBeaver pada koneksi direct PostgreSQL.
-- Jika gagal, ROLLBACK; tidak ada migration bisnis yang terpisah dari ledger.
BEGIN;
SET LOCAL search_path=public,pg_catalog;
SET LOCAL lock_timeout='10s';
SELECT pg_advisory_xact_lock(727274);
DO $ledger$
DECLARE f text;
BEGIN
    IF to_regclass('public.schema_migrations') IS NULL THEN RAISE EXCEPTION 'Ledger tidak tersedia; verifikasi migration 001–021.'; END IF;
    IF EXISTS(SELECT 1 FROM public.schema_migrations WHERE filename='022_event_location_editing.sql') THEN RAISE EXCEPTION '022 telah tercatat; tidak perlu dijalankan ulang.'; END IF;
    FOREACH f IN ARRAY ARRAY[
        '001_database.sql',
        '002_payment.sql',
        '003_constraints.sql',
        '004_hapus_roles_kode.sql',
        '005_jadwal_penjualan_tiket.sql',
        '006_soft_delete_and_snapshot.sql',
        '007_fk_constraints.sql',
        '008_remove_published_status.sql',
        '009_password_changed_at.sql',
        '010_rate_limits.sql',
        '011_admin_notification_state.sql',
        '012_pengajuan_akun_penyelenggara.sql',
        '013_nama_penyelenggara_event.sql',
        '014_p0_payment_ticket_integrity.sql',
        '015_ticket_checkin_audit.sql',
        '016_event_status_audit.sql',
        '017_account_application_audit_and_query_indexes.sql',
        '018_rundown_committee_snapshot.sql',
        '019_event_owner_operation_audit.sql',
        '020_spatial_event_locations.sql',
        '021_database_integrity_hardening.sql'
    ] LOOP
        IF NOT EXISTS(SELECT 1 FROM public.schema_migrations WHERE filename=f) THEN RAISE EXCEPTION 'Migration % belum tercatat. Jangan menandai tanpa verifikasi.',f; END IF;
    END LOOP;
    IF (SELECT count(*) FROM public.schema_migrations)<>21 THEN RAISE EXCEPTION 'Ledger bukan baseline 001–021.'; END IF;
END $ledger$;
-- Additive location review workflow. No existing business rows are updated/deleted.
SET LOCAL search_path = public, pg_catalog;
SET LOCAL lock_timeout = '10s';
ALTER TABLE events ADD COLUMN location_revision BIGINT NOT NULL DEFAULT 0 CHECK (location_revision >= 0);

-- Revision detects stale forms and requests, including withdrawal/re-submission cycles.
-- Approved -> published is compatible with a pending location request if nothing else changes.
CREATE FUNCTION tixora_bump_location_revision() RETURNS trigger
LANGUAGE plpgsql SET search_path=pg_catalog,public AS $$
BEGIN
    NEW.location_revision := OLD.location_revision;
    IF NEW.nama_tempat IS DISTINCT FROM OLD.nama_tempat
       OR NEW.kota IS DISTINCT FROM OLD.kota
       OR public.ST_AsEWKB(NEW.location::geometry) IS DISTINCT FROM public.ST_AsEWKB(OLD.location::geometry)
       OR NEW.tanggal_mulai IS DISTINCT FROM OLD.tanggal_mulai
       OR NEW.tanggal_selesai IS DISTINCT FROM OLD.tanggal_selesai
       OR NEW.owner_id IS DISTINCT FROM OLD.owner_id
       OR NEW.deleted_at IS DISTINCT FROM OLD.deleted_at
       OR (NEW.status_verifikasi IS DISTINCT FROM OLD.status_verifikasi
           AND NOT (OLD.status_verifikasi='DISETUJUI' AND NEW.status_verifikasi='TERBIT')) THEN
        NEW.location_revision := OLD.location_revision + 1;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_event_location_revision BEFORE UPDATE ON events
FOR EACH ROW EXECUTE FUNCTION tixora_bump_location_revision();

CREATE TABLE event_location_requests (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    event_id UUID NOT NULL REFERENCES events(id) ON DELETE RESTRICT,
    owner_id UUID NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    base_revision BIGINT NOT NULL CHECK (base_revision >= 0),
    old_venue VARCHAR(255) NOT NULL,
    old_city VARCHAR(100) NOT NULL,
    old_lat DOUBLE PRECISION,
    old_lng DOUBLE PRECISION,
    new_venue VARCHAR(255) NOT NULL CHECK (length(btrim(new_venue)) > 0),
    new_city VARCHAR(100) NOT NULL CHECK (length(btrim(new_city)) > 0),
    new_lat DOUBLE PRECISION NOT NULL CHECK (new_lat BETWEEN -90 AND 90),
    new_lng DOUBLE PRECISION NOT NULL CHECK (new_lng BETWEEN -180 AND 180),
    reason TEXT NOT NULL CHECK (length(btrim(reason)) BETWEEN 1 AND 1000),
    status VARCHAR(20) NOT NULL DEFAULT 'MENUNGGU' CHECK (status IN ('MENUNGGU','DISETUJUI','DITOLAK','DITARIK')),
    requested_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    resolved_by UUID REFERENCES users(id) ON DELETE RESTRICT,
    resolved_at TIMESTAMPTZ,
    decision_note TEXT CHECK (decision_note IS NULL OR length(btrim(decision_note)) BETWEEN 1 AND 1000),
    CONSTRAINT chk_location_request_old_coords CHECK (
        (old_lat IS NULL AND old_lng IS NULL) OR
        (old_lat IS NOT NULL AND old_lng IS NOT NULL AND old_lat BETWEEN -90 AND 90 AND old_lng BETWEEN -180 AND 180)
    ),
    CONSTRAINT chk_location_request_changed CHECK (old_venue<>new_venue OR old_city<>new_city OR old_lat IS DISTINCT FROM new_lat OR old_lng IS DISTINCT FROM new_lng),
    CONSTRAINT chk_location_request_resolution CHECK (
        (status='MENUNGGU' AND resolved_by IS NULL AND resolved_at IS NULL AND decision_note IS NULL) OR
        (status<>'MENUNGGU' AND resolved_by IS NOT NULL AND resolved_at IS NOT NULL AND resolved_at>=requested_at
         AND (status<>'DITOLAK' OR decision_note IS NOT NULL)
         AND (status<>'DITARIK' OR resolved_by=owner_id))
    )
);
CREATE UNIQUE INDEX uq_location_request_pending ON event_location_requests(event_id) WHERE status='MENUNGGU';
CREATE INDEX idx_location_request_event_time ON event_location_requests(event_id, requested_at DESC, id);
CREATE INDEX idx_location_request_status_time ON event_location_requests(status, requested_at DESC, id);
CREATE INDEX idx_location_request_owner ON event_location_requests(owner_id);
CREATE INDEX idx_location_request_resolved_by ON event_location_requests(resolved_by) WHERE resolved_by IS NOT NULL;

-- Requests are historical records; only a single pending -> terminal decision is allowed.
CREATE FUNCTION tixora_location_request_history() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public AS $$
DECLARE ev record;
BEGIN
    IF TG_OP='INSERT' THEN
        SELECT owner_id,location_revision,status_verifikasi,deleted_at,tanggal_mulai,nama_tempat,kota,
               ST_Y(location::geometry) AS lat,ST_X(location::geometry) AS lng INTO ev
        FROM public.events WHERE id=NEW.event_id FOR UPDATE;
        IF NOT FOUND THEN RAISE EXCEPTION 'Acara tidak ditemukan' USING ERRCODE='23503'; END IF;
        IF NEW.status<>'MENUNGGU' OR NEW.owner_id<>ev.owner_id OR NEW.base_revision<>ev.location_revision
           OR ev.deleted_at IS NOT NULL OR ev.status_verifikasi NOT IN ('DISETUJUI','TERBIT')
           OR ev.tanggal_mulai<=clock_timestamp()::timestamp
           OR NEW.old_venue<>ev.nama_tempat OR NEW.old_city<>ev.kota
           OR (NEW.old_lat IS NULL) IS DISTINCT FROM (ev.lat IS NULL)
           OR (NEW.old_lng IS NULL) IS DISTINCT FROM (ev.lng IS NULL)
           OR COALESCE(ABS(NEW.old_lat-ev.lat)>=0.0000001,FALSE)
           OR COALESCE(ABS(NEW.old_lng-ev.lng)>=0.0000001,FALSE)
           OR EXISTS(SELECT 1 FROM public.ticket_checkin_logs WHERE event_id=NEW.event_id)
           OR EXISTS(SELECT 1 FROM public.tickets WHERE event_id=NEW.event_id AND (status_tiket='SUDAH_PAKAI' OR status_kehadiran IS TRUE)) THEN
            RAISE EXCEPTION 'Pengajuan lokasi tidak sesuai keadaan resmi acara' USING ERRCODE='23514';
        END IF;
        RETURN NEW;
    END IF;
    IF TG_OP='DELETE' THEN
        RAISE EXCEPTION 'Riwayat pengajuan lokasi tidak dapat dihapus' USING ERRCODE='23514';
    END IF;
    IF OLD.status <> 'MENUNGGU' OR NEW.status='MENUNGGU'
       OR (to_jsonb(NEW) - ARRAY['status','resolved_by','resolved_at','decision_note'])
          IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','resolved_by','resolved_at','decision_note']) THEN
        RAISE EXCEPTION 'Pengajuan lokasi tidak dapat diubah atau diproses ulang' USING ERRCODE='23514';
    END IF;
    IF NEW.status='DISETUJUI' THEN
        SELECT owner_id,location_revision,status_verifikasi,deleted_at,tanggal_mulai,nama_tempat,kota,
               ST_Y(location::geometry) AS lat,ST_X(location::geometry) AS lng INTO ev
        FROM public.events WHERE id=NEW.event_id FOR UPDATE;
        IF NOT FOUND THEN RAISE EXCEPTION 'Acara tidak ditemukan' USING ERRCODE='23503'; END IF;
        IF ev.owner_id<>NEW.owner_id OR ev.location_revision<>NEW.base_revision+1
           OR ev.deleted_at IS NOT NULL OR ev.status_verifikasi NOT IN ('DISETUJUI','TERBIT')
           OR ev.tanggal_mulai<=clock_timestamp()::timestamp
           OR ev.nama_tempat<>NEW.new_venue OR ev.kota<>NEW.new_city OR ev.lat IS NULL OR ev.lng IS NULL
           OR ABS(ev.lat-NEW.new_lat)>=0.0000001 OR ABS(ev.lng-NEW.new_lng)>=0.0000001
           OR EXISTS(SELECT 1 FROM public.ticket_checkin_logs WHERE event_id=NEW.event_id)
           OR EXISTS(SELECT 1 FROM public.tickets WHERE event_id=NEW.event_id AND (status_tiket='SUDAH_PAKAI' OR status_kehadiran IS TRUE)) THEN
            RAISE EXCEPTION 'Persetujuan tidak sesuai lokasi resmi acara' USING ERRCODE='23514';
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_location_request_history BEFORE INSERT OR UPDATE OR DELETE ON event_location_requests
FOR EACH ROW EXECUTE FUNCTION tixora_location_request_history();

INSERT INTO public.schema_migrations(filename) VALUES ('022_event_location_editing.sql');
COMMIT;
