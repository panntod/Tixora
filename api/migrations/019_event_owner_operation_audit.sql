-- Durable audit trail for Event Owner operational changes.
-- Event id is intentionally not FK-constrained so history survives hard deletion of drafts.
CREATE TABLE IF NOT EXISTS event_owner_action_logs (
 id UUID PRIMARY KEY DEFAULT gen_random_uuid(), event_id UUID NOT NULL,
 actor_id UUID NULL REFERENCES users(id) ON DELETE SET NULL,
 action_type VARCHAR(60) NOT NULL, target_type VARCHAR(30) NOT NULL,
 target_id UUID NULL, summary JSONB NOT NULL DEFAULT '{}'::jsonb,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_event_owner_action_event_time ON event_owner_action_logs(event_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_event_owner_action_actor_time ON event_owner_action_logs(actor_id, created_at DESC);
