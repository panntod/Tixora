-- 021: integritas database TIXORA. Dijalankan dalam transaksi runner atau wrapper DBeaver.
-- Tidak ada DELETE/TRUNCATE/UPDATE data bisnis. Data yang melanggar menghentikan transaksi.
SET LOCAL search_path = public, pg_catalog;
SET LOCAL lock_timeout = '10s';
LOCK TABLE roles, users, events, ticket_categories, tickets, payments, committees, rundowns, rab_details, ticket_checkin_logs IN SHARE ROW EXCLUSIVE MODE;
DO $preflight$
DECLARE temuan record;
BEGIN
    FOR temuan IN
SELECT 'BLOKIR' AS tingkat, 'role_wajib' AS pemeriksaan, q.id FROM (SELECT v.id::text AS id FROM (VALUES ('b0000000-0000-4000-8000-000000000001'::uuid),('b0000000-0000-4000-8000-000000000002'::uuid),('b0000000-0000-4000-8000-000000000003'::uuid)) v(id) LEFT JOIN roles r ON r.id=v.id WHERE r.id IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kategori_lintas_acara' AS pemeriksaan, q.id FROM (SELECT t.id::text FROM tickets t LEFT JOIN ticket_categories c ON c.id=t.ticket_category_id WHERE t.ticket_category_id IS NOT NULL AND (c.id IS NULL OR c.event_id<>t.event_id)) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'pembayaran_pemilik' AS pemeriksaan, q.id FROM (SELECT p.id::text FROM payments p LEFT JOIN tickets t ON t.id=p.ticket_id WHERE t.id IS NULL OR p.user_id<>t.user_id) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'rundown_lintas_acara' AS pemeriksaan, q.id FROM (SELECT r.id::text FROM rundowns r LEFT JOIN committees c ON c.id=r.committee_id WHERE r.committee_id IS NOT NULL AND (c.id IS NULL OR c.event_id<>r.event_id)) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'checkin_relasi_status_waktu' AS pemeriksaan, q.id FROM (SELECT l.id::text FROM ticket_checkin_logs l LEFT JOIN tickets t ON t.id=l.ticket_id WHERE t.id IS NULL OR l.event_id<>t.event_id OR l.participant_id<>t.user_id OR t.status_tiket IS DISTINCT FROM 'SUDAH_PAKAI' OR t.status_kehadiran IS DISTINCT FROM TRUE OR l.checked_in_at<t.waktu_daftar) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'pengguna_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM users WHERE is_active IS NULL OR (status_pengajuan IS NOT NULL AND status_pengajuan NOT IN ('MENUNGGU','DISETUJUI','DITOLAK'))) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'acara_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM events WHERE status_verifikasi IS NULL OR status_verifikasi NOT IN ('DRAF','MENUNGGU_TINJAUAN','DISETUJUI','TERBIT','DITOLAK','SELESAI','BATAL') OR kuota<0 OR tanggal_selesai<tanggal_mulai OR (status_verifikasi IN ('MENUNGGU_TINJAUAN','DISETUJUI','TERBIT','SELESAI') AND (tanggal_selesai<=tanggal_mulai OR kuota<=0))) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kategori_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM ticket_categories WHERE kuota<0 OR harga<0 OR harga='NaN'::numeric OR wajib_ktm IS NULL OR berakhir_dijual<mulai_dijual) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kehadiran_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM tickets WHERE status_tiket IS NULL OR status_tiket NOT IN ('AKTIF','MENUNGGU_PEMBAYARAN','SUDAH_PAKAI','BATAL') OR status_kehadiran IS NULL OR status_kehadiran IS DISTINCT FROM (status_tiket='SUDAH_PAKAI') OR waktu_daftar IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'pembayaran_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM payments WHERE status NOT IN ('MENUNGGU','BERHASIL','KEDALUWARSA','DIBATALKAN') OR jumlah<=0 OR jumlah='NaN'::numeric OR created_at IS NULL OR batas_waktu<=created_at OR (status='BERHASIL' AND (dibayar_pada IS NULL OR dibayar_pada<created_at OR dibayar_pada>batas_waktu)) OR (status<>'BERHASIL' AND dibayar_pada IS NOT NULL) OR (snapshot_harga IS NOT NULL AND (snapshot_harga<0 OR snapshot_harga='NaN'::numeric))) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'rab_invalid' AS pemeriksaan, q.id FROM (SELECT id::text FROM rab_details WHERE rencana IS NULL OR realisasi IS NULL OR rencana<0 OR realisasi<0 OR rencana='NaN'::numeric OR realisasi='NaN'::numeric) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'pendaftaran_ganda' AS pemeriksaan, q.id FROM (SELECT event_id::text||'/'||user_id::text FROM tickets WHERE status_tiket IN ('AKTIF','MENUNGGU_PEMBAYARAN','SUDAH_PAKAI') GROUP BY event_id,user_id HAVING COUNT(*)>1) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'order_ganda' AS pemeriksaan, q.id FROM (SELECT ticket_id::text FROM payments GROUP BY ticket_id HAVING COUNT(*)>1) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'checkin_ganda' AS pemeriksaan, q.id FROM (SELECT ticket_id::text FROM ticket_checkin_logs GROUP BY ticket_id HAVING COUNT(*)>1) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kuota_acara' AS pemeriksaan, q.id FROM (SELECT e.id::text FROM events e JOIN tickets t ON t.event_id=e.id WHERE t.status_tiket IN ('AKTIF','MENUNGGU_PEMBAYARAN','SUDAH_PAKAI') GROUP BY e.id,e.kuota HAVING COUNT(*)>e.kuota) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kuota_kategori' AS pemeriksaan, q.id FROM (SELECT c.id::text FROM ticket_categories c JOIN tickets t ON t.ticket_category_id=c.id WHERE t.status_tiket IN ('AKTIF','MENUNGGU_PEMBAYARAN','SUDAH_PAKAI') GROUP BY c.id,c.kuota HAVING COUNT(*)>c.kuota) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'alokasi_kategori' AS pemeriksaan, q.id FROM (SELECT e.id::text FROM events e JOIN ticket_categories c ON c.event_id=e.id GROUP BY e.id,e.kuota HAVING SUM(c.kuota)>e.kuota) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'status_tiket_pembayaran' AS pemeriksaan, q.id FROM (SELECT t.id::text FROM tickets t LEFT JOIN payments p ON p.ticket_id=t.id LEFT JOIN ticket_categories c ON c.id=t.ticket_category_id WHERE
 (t.status_tiket='MENUNGGU_PEMBAYARAN' AND p.status IS DISTINCT FROM 'MENUNGGU') OR
 (p.id IS NOT NULL AND ((p.status='MENUNGGU' AND t.status_tiket<>'MENUNGGU_PEMBAYARAN') OR (p.status IN ('KEDALUWARSA','DIBATALKAN') AND t.status_tiket<>'BATAL') OR (p.status='BERHASIL' AND t.status_tiket NOT IN ('AKTIF','SUDAH_PAKAI','BATAL')))) OR
 (t.status_tiket IN ('AKTIF','SUDAH_PAKAI') AND COALESCE((to_jsonb(t)->>'harga_saat_daftar')::numeric, c.harga,0)>0 AND p.status IS DISTINCT FROM 'BERHASIL') OR
 ((to_jsonb(t)->>'harga_saat_daftar') IS NOT NULL AND ((to_jsonb(t)->>'harga_saat_daftar')::numeric=0 AND p.id IS NOT NULL OR p.id IS NOT NULL AND (p.jumlah<>(to_jsonb(t)->>'harga_saat_daftar')::numeric OR (p.snapshot_harga IS NOT NULL AND p.snapshot_harga<>(to_jsonb(t)->>'harga_saat_daftar')::numeric))))) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'event_owner_orphan' AS pemeriksaan, q.id FROM (SELECT e.id::text FROM events e LEFT JOIN users u ON u.id=e.owner_id WHERE u.id IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'user_role_orphan' AS pemeriksaan, q.id FROM (SELECT u.id::text FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE r.id IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'peserta_or_event_orphan' AS pemeriksaan, q.id FROM (SELECT t.id::text FROM tickets t LEFT JOIN users u ON u.id=t.user_id LEFT JOIN events e ON e.id=t.event_id WHERE u.id IS NULL OR e.id IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'kategori_orphan' AS pemeriksaan, q.id FROM (SELECT c.id::text FROM ticket_categories c LEFT JOIN events e ON e.id=c.event_id WHERE e.id IS NULL) AS q(id)
UNION ALL
SELECT 'BLOKIR' AS tingkat, 'operasional_orphan' AS pemeriksaan, q.id FROM (SELECT x.id::text FROM (SELECT id,event_id FROM committees UNION ALL SELECT id,event_id FROM rundowns UNION ALL SELECT id,event_id FROM rab_details) x LEFT JOIN events e ON e.id=x.event_id WHERE e.id IS NULL) AS q(id)

UNION ALL
SELECT 'BLOKIR' AS tingkat, 'rundown_waktu' AS pemeriksaan, q.id FROM (SELECT id::text FROM rundowns WHERE NOT (btrim(waktu_mulai) ~ '^([0-9]|[01][0-9]|2[0-3])[.:][0-5][0-9]$' AND btrim(waktu_selesai) ~ '^([0-9]|[01][0-9]|2[0-3])[.:][0-5][0-9]$' AND lpad(replace(btrim(waktu_selesai),':','.'),5,'0') > lpad(replace(btrim(waktu_mulai),':','.'),5,'0'))) AS q(id)
    LOOP
        RAISE EXCEPTION 'Migrasi 021 dihentikan: % (ID %). Jalankan bin/sql/check_integrity.sql.', temuan.pemeriksaan, temuan.id;
    END LOOP;
END $preflight$;

ALTER TABLE users ADD COLUMN IF NOT EXISTS foto_profil VARCHAR(255);
-- Harga saat pendaftaran baru. NULL berarti riwayat lama, tidak ditebak atau diubah.
ALTER TABLE tickets ADD COLUMN IF NOT EXISTS harga_saat_daftar NUMERIC(12,2);
COMMENT ON COLUMN tickets.harga_saat_daftar IS 'Harga saat pendaftaran; NULL untuk tiket historis sebelum migrasi 021.';

ALTER TABLE users ALTER COLUMN is_active SET NOT NULL;
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='users'::regclass AND conname='users_status_pengajuan_check') THEN
        ALTER TABLE users ADD CONSTRAINT users_status_pengajuan_check CHECK (status_pengajuan IN ('MENUNGGU','DISETUJUI','DITOLAK'));
    END IF;
END $$;
ALTER TABLE users VALIDATE CONSTRAINT users_status_pengajuan_check;
ALTER TABLE events ALTER COLUMN status_verifikasi SET NOT NULL;
ALTER TABLE ticket_categories ALTER COLUMN wajib_ktm SET NOT NULL;
ALTER TABLE tickets ALTER COLUMN status_tiket SET NOT NULL, ALTER COLUMN status_kehadiran SET NOT NULL, ALTER COLUMN waktu_daftar SET NOT NULL;
ALTER TABLE payments ALTER COLUMN created_at SET NOT NULL;
ALTER TABLE rab_details ALTER COLUMN rencana SET NOT NULL, ALTER COLUMN realisasi SET NOT NULL;
ALTER TABLE events ADD CONSTRAINT chk_events_ready_dates_quota CHECK (status_verifikasi NOT IN ('MENUNGGU_TINJAUAN','DISETUJUI','TERBIT','SELESAI') OR (tanggal_selesai>tanggal_mulai AND kuota>0));
ALTER TABLE rundowns ADD CONSTRAINT chk_rundowns_valid_time CHECK (btrim(waktu_mulai) ~ '^([0-9]|[01][0-9]|2[0-3])[.:][0-5][0-9]$' AND btrim(waktu_selesai) ~ '^([0-9]|[01][0-9]|2[0-3])[.:][0-5][0-9]$' AND lpad(replace(btrim(waktu_selesai),':','.'),5,'0') > lpad(replace(btrim(waktu_mulai),':','.'),5,'0'));
ALTER TABLE tickets ADD CONSTRAINT chk_tickets_kehadiran_consistent CHECK (status_kehadiran = (status_tiket='SUDAH_PAKAI')),
 ADD CONSTRAINT chk_tickets_harga_saat_daftar CHECK (harga_saat_daftar >= 0 AND harga_saat_daftar <> 'NaN'::numeric);
ALTER TABLE ticket_categories ADD CONSTRAINT chk_categories_sale_period CHECK (berakhir_dijual >= mulai_dijual),
 ADD CONSTRAINT chk_categories_harga_finite CHECK (harga <> 'NaN'::numeric);
ALTER TABLE payments ADD CONSTRAINT chk_payments_time_consistent CHECK (batas_waktu > created_at AND ((status='BERHASIL' AND dibayar_pada IS NOT NULL AND dibayar_pada BETWEEN created_at AND batas_waktu) OR (status<>'BERHASIL' AND dibayar_pada IS NULL))),
 ADD CONSTRAINT chk_payments_amount_finite CHECK (jumlah <> 'NaN'::numeric AND (snapshot_harga IS NULL OR (snapshot_harga >= 0 AND snapshot_harga <> 'NaN'::numeric)));
ALTER TABLE rab_details ADD CONSTRAINT chk_rab_finite CHECK (rencana <> 'NaN'::numeric AND realisasi <> 'NaN'::numeric);

-- Validasi CHECK lama secara eksplisit, bukan menambah duplikat.
ALTER TABLE events VALIDATE CONSTRAINT chk_events_status;
ALTER TABLE events VALIDATE CONSTRAINT chk_events_kuota;
ALTER TABLE events VALIDATE CONSTRAINT chk_events_tanggal;
ALTER TABLE ticket_categories VALIDATE CONSTRAINT chk_ticket_categories_kuota;
ALTER TABLE ticket_categories VALIDATE CONSTRAINT chk_ticket_categories_harga;
ALTER TABLE tickets VALIDATE CONSTRAINT chk_tickets_status;
ALTER TABLE payments VALIDATE CONSTRAINT chk_payments_status;
ALTER TABLE payments VALIDATE CONSTRAINT chk_payments_jumlah;
ALTER TABLE payments VALIDATE CONSTRAINT chk_payments_jumlah_positive;
ALTER TABLE rab_details VALIDATE CONSTRAINT chk_rab_nilai;

-- Target composite FK membutuhkan unique index non-partial walaupun id sudah PK.
ALTER TABLE ticket_categories ADD CONSTRAINT uq_categories_id_event UNIQUE (id,event_id);
ALTER TABLE tickets ADD CONSTRAINT uq_tickets_id_user UNIQUE (id,user_id), ADD CONSTRAINT uq_tickets_id_event_user UNIQUE (id,event_id,user_id);
ALTER TABLE committees ADD CONSTRAINT uq_committees_id_event UNIQUE (id,event_id);
ALTER TABLE tickets DROP CONSTRAINT tickets_ticket_category_id_fkey,
 ADD CONSTRAINT fk_tickets_category_event FOREIGN KEY (ticket_category_id,event_id) REFERENCES ticket_categories(id,event_id) ON DELETE RESTRICT,
 DROP CONSTRAINT tickets_event_id_fkey,
 ADD CONSTRAINT tickets_event_id_fkey FOREIGN KEY(event_id) REFERENCES events(id) ON DELETE RESTRICT;
ALTER TABLE payments DROP CONSTRAINT payments_ticket_id_fkey,
 ADD CONSTRAINT fk_payments_ticket_user FOREIGN KEY(ticket_id,user_id) REFERENCES tickets(id,user_id) ON DELETE RESTRICT,
 DROP CONSTRAINT payments_user_id_fkey,
 ADD CONSTRAINT payments_user_id_fkey FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE RESTRICT;
-- FK lama SET NULL dipertahankan untuk kompatibilitas PostgreSQL sebelum 15.
-- Constraint komposit diperiksa akhir transaksi setelah FK lama mengosongkan committee_id.
ALTER TABLE rundowns ADD CONSTRAINT fk_rundowns_committee_event FOREIGN KEY(committee_id,event_id) REFERENCES committees(id,event_id) DEFERRABLE INITIALLY DEFERRED;
ALTER TABLE ticket_checkin_logs DROP CONSTRAINT ticket_checkin_logs_ticket_id_fkey,
 ADD CONSTRAINT fk_checkin_ticket_event_user FOREIGN KEY(ticket_id,event_id,participant_id) REFERENCES tickets(id,event_id,user_id) ON DELETE RESTRICT;
-- Index FK participant_id belum tersedia; index ticket_id unique sudah mendukung composite FK log.
CREATE INDEX idx_checkin_participant ON ticket_checkin_logs(participant_id);
-- Index FK admin_id/ditinjau_oleh untuk tindakan ON DELETE SET NULL dan lookup histori.
CREATE INDEX idx_application_logs_admin ON account_application_logs(admin_id) WHERE admin_id IS NOT NULL;
CREATE INDEX idx_users_ditinjau_oleh ON users(ditinjau_oleh) WHERE ditinjau_oleh IS NOT NULL;

-- Snapshot dari kategori yang terkunci; harga historis tidak diubah ketika kategori berubah.
CREATE FUNCTION tixora_ticket_insert_price() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public AS $$
BEGIN
    IF NEW.ticket_category_id IS NULL THEN
        IF EXISTS (SELECT 1 FROM public.ticket_categories WHERE event_id=NEW.event_id) THEN
            RAISE EXCEPTION 'Kategori wajib untuk acara yang menyediakan kategori' USING ERRCODE='23514';
        END IF;
        NEW.harga_saat_daftar := 0;
    ELSE
        SELECT harga INTO NEW.harga_saat_daftar FROM public.ticket_categories WHERE id=NEW.ticket_category_id AND event_id=NEW.event_id FOR SHARE;
        IF NOT FOUND THEN RAISE EXCEPTION 'Kategori tiket tidak sesuai acara' USING ERRCODE='23503'; END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_ticket_insert_price BEFORE INSERT ON tickets FOR EACH ROW EXECUTE FUNCTION tixora_ticket_insert_price();

-- Identitas/nominal historis tidak boleh dipindahkan; tiket terpakai tidak dapat diaktifkan ulang.
CREATE FUNCTION tixora_ticket_history_guard() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public AS $$
BEGIN
    IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Riwayat tiket tidak dapat dihapus' USING ERRCODE='23514'; END IF;
    IF ROW(NEW.id,NEW.event_id,NEW.user_id,NEW.ticket_category_id,NEW.harga_saat_daftar,NEW.waktu_daftar) IS DISTINCT FROM ROW(OLD.id,OLD.event_id,OLD.user_id,OLD.ticket_category_id,OLD.harga_saat_daftar,OLD.waktu_daftar) THEN
        RAISE EXCEPTION 'Identitas dan harga historis tiket tidak dapat diubah' USING ERRCODE='23514';
    END IF;
    IF OLD.status_tiket IN ('SUDAH_PAKAI','BATAL') AND NEW.status_tiket IS DISTINCT FROM OLD.status_tiket THEN
        RAISE EXCEPTION 'Status tiket terminal tidak dapat diaktifkan ulang' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_ticket_history_guard BEFORE UPDATE OR DELETE ON tickets FOR EACH ROW EXECUTE FUNCTION tixora_ticket_history_guard();
CREATE FUNCTION tixora_payment_history_guard() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public AS $$
BEGIN
    IF ROW(NEW.id,NEW.ticket_id,NEW.user_id,NEW.jumlah,NEW.order_id,NEW.created_at,NEW.batas_waktu,NEW.snapshot_nama,NEW.snapshot_email,NEW.snapshot_kategori,NEW.snapshot_harga) IS DISTINCT FROM ROW(OLD.id,OLD.ticket_id,OLD.user_id,OLD.jumlah,OLD.order_id,OLD.created_at,OLD.batas_waktu,OLD.snapshot_nama,OLD.snapshot_email,OLD.snapshot_kategori,OLD.snapshot_harga) OR
       (OLD.status<>'MENUNGGU' AND ROW(NEW.status,NEW.metode,NEW.kode_pembayaran) IS DISTINCT FROM ROW(OLD.status,OLD.metode,OLD.kode_pembayaran)) OR
       (OLD.status='BERHASIL' AND NEW.dibayar_pada IS DISTINCT FROM OLD.dibayar_pada) THEN
        RAISE EXCEPTION 'Identitas, nominal atau status final pembayaran tidak dapat diubah' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_payment_history_guard BEFORE UPDATE ON payments FOR EACH ROW EXECUTE FUNCTION tixora_payment_history_guard();

-- Pemeriksaan lintas tabel ditunda sampai COMMIT: transaksi yang membuat tiket dahulu,
-- kemudian order atau memperbarui payment dahulu tetap sah. Kunci tiket untuk serialisasi.
CREATE FUNCTION tixora_assert_ticket_payment(p_ticket uuid) RETURNS void LANGUAGE plpgsql SET search_path=pg_catalog,public AS $$
DECLARE t record; p record; price numeric;
BEGIN
    SELECT * INTO t FROM public.tickets WHERE id=p_ticket FOR NO KEY UPDATE;
    IF NOT FOUND THEN RETURN; END IF;
    SELECT * INTO p FROM public.payments WHERE ticket_id=p_ticket;
    -- Untuk tiket lama yang belum memiliki snapshot, harga kategori hanya dipakai bila order tidak ada.
    price := t.harga_saat_daftar;
    IF price IS NULL AND p.id IS NULL THEN
        SELECT harga INTO price FROM public.ticket_categories WHERE id=t.ticket_category_id;
    END IF;
    IF (t.status_tiket='MENUNGGU_PEMBAYARAN' AND p.status IS DISTINCT FROM 'MENUNGGU') OR
       (p.id IS NOT NULL AND ((p.status='MENUNGGU' AND t.status_tiket<>'MENUNGGU_PEMBAYARAN') OR (p.status IN ('KEDALUWARSA','DIBATALKAN') AND t.status_tiket<>'BATAL') OR (p.status='BERHASIL' AND t.status_tiket NOT IN ('AKTIF','SUDAH_PAKAI','BATAL')))) OR
       (t.status_tiket IN ('AKTIF','SUDAH_PAKAI') AND COALESCE(price,0)>0 AND p.status IS DISTINCT FROM 'BERHASIL') OR
       (t.harga_saat_daftar IS NOT NULL AND p.id IS NOT NULL AND (t.harga_saat_daftar=0 OR p.jumlah<>t.harga_saat_daftar OR (p.snapshot_harga IS NOT NULL AND p.snapshot_harga<>t.harga_saat_daftar))) THEN
        RAISE EXCEPTION 'Status atau nominal tiket dan pembayaran tidak konsisten (tiket %)', p_ticket USING ERRCODE='23514';
    END IF;
END $$;
CREATE FUNCTION tixora_check_ticket_payment() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public AS $$
BEGIN
    IF TG_TABLE_NAME='tickets' THEN
        PERFORM public.tixora_assert_ticket_payment(NEW.id);
    ELSIF TG_OP='DELETE' THEN
        -- Riwayat order tidak boleh dihapus melalui DML biasa; tidak ada fitur refund/purge.
        RAISE EXCEPTION 'Riwayat pembayaran tidak dapat dihapus' USING ERRCODE='23514';
    ELSE
        PERFORM public.tixora_assert_ticket_payment(NEW.ticket_id);
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER trg_ticket_payment_consistency AFTER INSERT OR UPDATE OF status_tiket ON tickets DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION tixora_check_ticket_payment();
CREATE CONSTRAINT TRIGGER trg_payment_ticket_consistency AFTER INSERT OR UPDATE OR DELETE ON payments DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION tixora_check_ticket_payment();

-- Check-in baru wajib mempunyai audit, tetapi log yang belum ada dari masa sebelum 015 tidak dipalsukan.
CREATE FUNCTION tixora_check_attendance() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,public AS $$
DECLARE t record; l record; tid uuid;
BEGIN
    IF TG_TABLE_NAME='tickets' THEN
        IF TG_OP='UPDATE' THEN
            IF OLD.status_tiket=NEW.status_tiket THEN RETURN NULL; END IF;
        END IF;
        tid := NEW.id;
    ELSE
        IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Riwayat check-in tidak dapat dihapus' USING ERRCODE='23514'; END IF;
        IF TG_OP='UPDATE' THEN RAISE EXCEPTION 'Riwayat check-in tidak dapat diubah' USING ERRCODE='23514'; END IF;
        tid := NEW.ticket_id;
    END IF;
    SELECT * INTO t FROM public.tickets WHERE id=tid;
    IF NOT FOUND THEN RETURN NULL; END IF;
    SELECT * INTO l FROM public.ticket_checkin_logs WHERE ticket_id=tid;
    IF (t.status_tiket='SUDAH_PAKAI' AND (l.id IS NULL OR l.checked_in_at<t.waktu_daftar)) OR
       (l.id IS NOT NULL AND t.status_tiket<>'SUDAH_PAKAI') THEN
        RAISE EXCEPTION 'Tiket dan audit check-in tidak konsisten (tiket %)', tid USING ERRCODE='23514';
    END IF;
    RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER trg_ticket_attendance_consistency AFTER INSERT OR UPDATE OF status_tiket ON tickets DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION tixora_check_attendance();
CREATE CONSTRAINT TRIGGER trg_checkin_attendance_consistency AFTER INSERT OR UPDATE OR DELETE ON ticket_checkin_logs DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION tixora_check_attendance();
