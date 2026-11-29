-- P1: auditable event state transitions with explicit actor and before/after states.
-- Keep event_submission_logs and moderation_logs for their existing UI/history contracts.
CREATE TABLE IF NOT EXISTS event_status_audit_logs (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    event_id UUID NOT NULL REFERENCES events(id) ON DELETE RESTRICT,
    previous_status VARCHAR(50) NOT NULL,
    new_status VARCHAR(50) NOT NULL,
    actor_id UUID REFERENCES users(id) ON DELETE SET NULL,
    actor_role VARCHAR(20) NOT NULL CHECK (actor_role IN ('EVENT_OWNER', 'ADMIN', 'SYSTEM')),
    note TEXT,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_event_status_audit_transition
        CHECK (previous_status <> new_status)
);

CREATE INDEX IF NOT EXISTS idx_event_status_audit_event_time
    ON event_status_audit_logs (event_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_event_status_audit_actor_time
    ON event_status_audit_logs (actor_id, created_at DESC);
