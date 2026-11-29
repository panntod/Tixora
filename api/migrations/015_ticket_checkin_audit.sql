-- P1: durable check-in audit trail. One successful check-in per ticket.
-- Existing attendance flags are not rewritten; only future successful scans add rows.
CREATE TABLE IF NOT EXISTS ticket_checkin_logs (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    ticket_id UUID NOT NULL UNIQUE REFERENCES tickets(id) ON DELETE RESTRICT,
    event_id UUID NOT NULL REFERENCES events(id) ON DELETE RESTRICT,
    participant_id UUID NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    scanned_by UUID NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
    checked_in_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_ticket_checkin_logs_event_time
    ON ticket_checkin_logs (event_id, checked_in_at DESC);
CREATE INDEX IF NOT EXISTS idx_ticket_checkin_logs_scanner_time
    ON ticket_checkin_logs (scanned_by, checked_in_at DESC);
