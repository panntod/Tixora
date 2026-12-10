-- Rollback schema hanya jika belum ada histori pengajuan ATAU edit langsung fitur baru.
-- Jika sudah ada histori, rollback KODE saja (pertahankan schema/ledger) atau buat forward-fix.
-- Hentikan writer, backup, uji pada branch terisolasi, ubah no -> yes setelah verifikasi.
BEGIN;
SET LOCAL search_path=public,pg_catalog;
SET LOCAL lock_timeout='10s';
SET LOCAL tixora.rollback_location_confirmed='no';
SELECT pg_advisory_xact_lock(727274);
LOCK TABLE events,event_location_requests,event_owner_action_logs IN SHARE ROW EXCLUSIVE MODE;
DO $$ BEGIN
    IF current_setting('tixora.rollback_location_confirmed')<>'yes' THEN RAISE EXCEPTION 'Konfirmasi rollback belum diberikan'; END IF;
    IF NOT EXISTS(SELECT 1 FROM schema_migrations WHERE filename='022_event_location_editing.sql') OR EXISTS(SELECT 1 FROM schema_migrations WHERE filename>'022_event_location_editing.sql') THEN RAISE EXCEPTION 'Ledger bukan 022 terakhir'; END IF;
    IF EXISTS(SELECT 1 FROM event_location_requests) OR EXISTS(SELECT 1 FROM event_owner_action_logs WHERE target_type='event_location') THEN RAISE EXCEPTION 'Ada histori lokasi; pertahankan skema dan data. Rollback DDL ditolak.'; END IF;
END $$;
DROP TRIGGER trg_location_request_history ON event_location_requests;
DROP TABLE event_location_requests;
DROP FUNCTION tixora_location_request_history();
DROP TRIGGER trg_event_location_revision ON events;
DROP FUNCTION tixora_bump_location_revision();
ALTER TABLE events DROP COLUMN location_revision;
DELETE FROM schema_migrations WHERE filename='022_event_location_editing.sql';
COMMIT;
