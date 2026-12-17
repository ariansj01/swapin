-- Additive analytics event metadata. Existing event IDs and names are preserved.
-- Apply once after a verified database backup. MariaDB 11.8 supports IF NOT EXISTS.
ALTER TABLE user_events
    ADD COLUMN IF NOT EXISTS event_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS session_key CHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS acquisition_source VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS acquisition_medium VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS acquisition_campaign VARCHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS device_category VARCHAR(16) NULL,
    ADD COLUMN IF NOT EXISTS dedupe_key CHAR(64) NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_user_events_dedupe_key ON user_events (dedupe_key);
CREATE INDEX IF NOT EXISTS idx_user_events_session_time ON user_events (session_key, created_at);
CREATE INDEX IF NOT EXISTS idx_user_events_source_time ON user_events (acquisition_source, created_at);
