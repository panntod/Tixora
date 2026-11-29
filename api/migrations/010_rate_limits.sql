
-- Migrasi 010: tabel rate limiting untuk login & password reset.
-- Idempotent. Data lama tidak terpengaruh.

CREATE TABLE IF NOT EXISTS rate_limits (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    identifier VARCHAR(255) NOT NULL,
    attempt_type VARCHAR(50) NOT NULL,
    success BOOLEAN NOT NULL DEFAULT FALSE,
    ip_address VARCHAR(45),
    user_agent VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_rate_limits_identifier_type_time
    ON rate_limits(identifier, attempt_type, created_at DESC);

-- Indeks biasa untuk mendukung proses cleanup.
-- CURRENT_TIMESTAMP tidak boleh digunakan dalam predicate partial index.
CREATE INDEX IF NOT EXISTS idx_rate_limits_cleanup
    ON rate_limits(created_at);

-- Cleanup otomatis: hapus rows > 24 jam saat migrasi dijalankan.
DELETE FROM rate_limits
WHERE created_at < CURRENT_TIMESTAMP - INTERVAL '24 hours';
