-- AISSeaStats 1.3.4 — data clean-up and excluded MMSIs
-- mmsi_ban: MMSIs whose messages are refused on arrival (a transmitter that jumps around, a test MMSI); set by the admin.
CREATE TABLE IF NOT EXISTS mmsi_ban (
  mmsi  INT UNSIGNED NOT NULL PRIMARY KEY,
  ts    INT UNSIGNED NOT NULL,
  note  VARCHAR(64)  NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- reject_daily: positions left out per vessel and day, at an impossible speed or beyond the maximum range;
-- the data analysis lists the vessels that jump around the most. Kept 90 days.
CREATE TABLE IF NOT EXISTS reject_daily (
  day    DATE         NOT NULL,
  mmsi   INT UNSIGNED NOT NULL,
  speed  INT UNSIGNED NOT NULL DEFAULT 0,
  far    INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (day, mmsi),
  KEY idx_mmsi (mmsi)
) ENGINE=InnoDB;
