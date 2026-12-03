-- Spatial foundation for TIXORA event locations (Package A+B+C).
-- Additive and backwards-compatible: legacy events may keep location NULL.
-- Requires PostGIS to be available on the target PostgreSQL service.
CREATE EXTENSION IF NOT EXISTS postgis;

ALTER TABLE events
    ADD COLUMN IF NOT EXISTS location GEOGRAPHY(POINT, 4326);

CREATE INDEX IF NOT EXISTS idx_events_location_gist
    ON events USING GIST (location)
    WHERE location IS NOT NULL;

COMMENT ON COLUMN events.location IS
    'Optional WGS84 point for the physical event venue; coordinates are selected by the event owner.';

-- Cache hasil forward-geocoding agar permintaan provider tidak diulang tanpa kebutuhan.
CREATE TABLE IF NOT EXISTS spatial_geocode_cache (
    query_hash CHAR(64) PRIMARY KEY,
    results JSONB NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP NOT NULL,
    CONSTRAINT spatial_geocode_cache_expiry_check CHECK (expires_at > created_at)
);
CREATE INDEX IF NOT EXISTS idx_spatial_geocode_cache_expiry
    ON spatial_geocode_cache (expires_at);
