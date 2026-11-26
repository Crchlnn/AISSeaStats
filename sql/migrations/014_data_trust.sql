-- AISSeaStats 1.2.2 — data trust
-- passage.exit_ts: time of the exit position. A late message (received after a newer one) no longer moves the
-- exit of a passage backwards, even when it arrives in a later batch. Open passages start from their last time.
-- ingest_log.rejected: messages or positions left out of a batch, by reason ("range:3,speed:1").
-- vessel.max_speed_ts: when the vessel reached its top speed, for the date of the "fastest" record.
ALTER TABLE passage ADD COLUMN IF NOT EXISTS exit_ts INT UNSIGNED NULL AFTER exit_lon;
UPDATE passage SET exit_ts = end_ts WHERE closed = 0 AND exit_lat IS NOT NULL AND exit_ts IS NULL;
ALTER TABLE ingest_log ADD COLUMN IF NOT EXISTS rejected VARCHAR(255) NULL AFTER accepted;
ALTER TABLE vessel ADD COLUMN IF NOT EXISTS max_speed_ts INT UNSIGNED NULL AFTER max_speed_kn;
