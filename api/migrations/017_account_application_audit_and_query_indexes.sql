-- P2: append-only decision history for organizer applications and indexes aligned
-- with observed queue/list predicates. Additive only; no existing business data is deleted.

CREATE TABLE IF NOT EXISTS account_application_logs (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id UUID NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    previous_status VARCHAR(20) NULL CHECK (previous_status IS NULL OR previous_status IN ('MENUNGGU','DISETUJUI','DITOLAK')),
    new_status VARCHAR(20) NOT NULL CHECK (new_status IN ('MENUNGGU','DISETUJUI','DITOLAK')),
    admin_id UUID NULL REFERENCES users(id) ON DELETE SET NULL,
    reason TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_account_application_logs_user_time
    ON account_application_logs(user_id, created_at DESC);

-- Existing users only expose their latest decision. Backfill that known state once;
-- this intentionally does not pretend to reconstruct decisions that were never logged.
INSERT INTO account_application_logs (user_id, previous_status, new_status, admin_id, reason, created_at)
SELECT u.id, NULL, u.status_pengajuan, u.ditinjau_oleh, u.alasan_penolakan_akun,
       COALESCE(u.ditinjau_pada, u.diajukan_pada, u.created_at, CURRENT_TIMESTAMP)
FROM users u
WHERE u.status_pengajuan IN ('MENUNGGU','DISETUJUI','DITOLAK')
  AND NOT EXISTS (
      SELECT 1 FROM account_application_logs l
      WHERE l.user_id = u.id AND l.new_status = u.status_pengajuan
        AND l.created_at = COALESCE(u.ditinjau_pada, u.diajukan_pada, u.created_at, CURRENT_TIMESTAMP)
  );


DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM users GROUP BY LOWER(email) HAVING COUNT(*) > 1) THEN
        RAISE EXCEPTION 'Migrasi P2 dihentikan: ditemukan email duplikat jika dibandingkan tanpa membedakan huruf besar/kecil. Rekonsiliasi akun secara manual sebelum migrasi.';
    END IF;
END $$;
CREATE UNIQUE INDEX IF NOT EXISTS uq_users_email_lower ON users(LOWER(email));

-- Queue and operational-list access paths. Existing single-column indexes remain useful
-- for other queries; these composites support the actual status/event + newest-first lists.
CREATE INDEX IF NOT EXISTS idx_users_pending_application_date
    ON users(diajukan_pada DESC) WHERE status_pengajuan = 'MENUNGGU';
CREATE INDEX IF NOT EXISTS idx_event_submission_status_time
    ON event_submission_logs(status, created_at DESC, event_id);
CREATE INDEX IF NOT EXISTS idx_tickets_event_status_time
    ON tickets(event_id, status_tiket, waktu_daftar DESC);
CREATE INDEX IF NOT EXISTS idx_tickets_event_time
    ON tickets(event_id, waktu_daftar DESC);
CREATE INDEX IF NOT EXISTS idx_tickets_user_created
    ON tickets(user_id, created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_events_owner_created
    ON events(owner_id, created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_events_status_created
    ON events(status_verifikasi, created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_users_role_created
    ON users(role_id, created_at DESC, id DESC);
