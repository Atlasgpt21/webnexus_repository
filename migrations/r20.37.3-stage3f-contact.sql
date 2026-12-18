CREATE TABLE IF NOT EXISTS pointer_contact_executions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 job_id BIGINT UNSIGNED NOT NULL UNIQUE,
 order_id BIGINT UNSIGNED NOT NULL,
 order_item_id BIGINT UNSIGNED NOT NULL,
 status VARCHAR(32) NOT NULL,
 provider_code VARCHAR(12) NULL,
 contact_handle VARCHAR(128) NULL,
 verified_at DATETIME NULL,
 note VARCHAR(500) NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NULL,
 INDEX idx_pointer_contact_order(order_id,order_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
