CREATE TABLE IF NOT EXISTS public_api_rate_limits (
  ip_hash CHAR(64) NOT NULL,
  window_start DATETIME NOT NULL,
  request_count SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (ip_hash),
  KEY idx_public_api_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
