-- AISSeaStats 1.3.0 — station health, roaming station, notification retries
-- receiver_metric: one row a minute read from AIS-catcher's web API (/api/v1/health, AIS-catcher 0.71 or later):
--   status 0 ok, 1 degraded, 2 down; messages of the last minute (all, channel A, channel B);
--   noise floor (dB, as AIS-catcher reports it) and its gap to the week's median; clipping (% of samples); offset (ppm).
CREATE TABLE IF NOT EXISTS receiver_metric (
  minute      INT UNSIGNED      NOT NULL PRIMARY KEY,
  status      TINYINT UNSIGNED  NULL,
  msgs        SMALLINT UNSIGNED NULL,
  ch_a        SMALLINT UNSIGNED NULL,
  ch_b        SMALLINT UNSIGNED NULL,
  noise       DECIMAL(6,1)      NULL,
  noise_delta DECIMAL(5,1)      NULL,
  clip        DECIMAL(5,1)      NULL,
  ppm         DECIMAL(5,1)      NULL
) ENGINE=InnoDB;
-- station_position: where a roaming station was, one row a minute at most (only in roaming mode).
CREATE TABLE IF NOT EXISTS station_position (
  minute INT UNSIGNED  NOT NULL PRIMARY KEY,
  lat    DECIMAL(8,5)  NOT NULL,
  lon    DECIMAL(9,5)  NOT NULL
) ENGINE=InnoDB;
-- notify_outbox: a message that could not be sent, tried again later (1, 5, 15, 60 minutes, then given up).
CREATE TABLE IF NOT EXISTS notify_outbox (
  id        INT UNSIGNED      NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created   INT UNSIGNED      NOT NULL,
  next_ts   INT UNSIGNED      NOT NULL,
  attempts  TINYINT UNSIGNED  NOT NULL DEFAULT 1,
  channel   VARCHAR(16)       NOT NULL,
  kind      VARCHAR(16)       NOT NULL,
  event     VARCHAR(32)       NOT NULL,
  title     VARCHAR(255)      NOT NULL,
  body      TEXT              NOT NULL,
  priority  TINYINT UNSIGNED  NOT NULL DEFAULT 3,
  extra     TEXT              NULL,
  last_error VARCHAR(300)     NULL,
  KEY idx_due (next_ts)
) ENGINE=InnoDB;
