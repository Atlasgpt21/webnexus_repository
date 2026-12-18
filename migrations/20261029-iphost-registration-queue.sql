CREATE TABLE IF NOT EXISTS wn_iphost_registration_queue (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 order_id BIGINT UNSIGNED NOT NULL,
 order_item_id BIGINT UNSIGNED NOT NULL,
 domain VARCHAR(253) NOT NULL,
 request_sha256 CHAR(64) NOT NULL,
 existing_manual TINYINT UNSIGNED NOT NULL DEFAULT 0,
 state VARCHAR(32) NOT NULL DEFAULT 'queued',
 error_code VARCHAR(80) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 claimed_at DATETIME NULL,
 transport_started_at DATETIME NULL,
 finished_at DATETIME NULL,
 UNIQUE KEY uq_registration_queue_item (order_item_id),
 UNIQUE KEY uq_registration_queue_domain (domain),
 KEY idx_registration_queue_state (state,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
