CREATE TABLE IF NOT EXISTS domain_registration_snapshots (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  order_item_id BIGINT UNSIGNED NOT NULL,
  domain VARCHAR(253) NOT NULL,
  registration_months INT UNSIGNED NOT NULL,
  registration_years INT UNSIGNED NOT NULL,
  nameserver1 VARCHAR(253) NOT NULL,
  nameserver2 VARCHAR(253) NOT NULL,
  registrant_json MEDIUMTEXT NOT NULL,
  registrant_confirmed TINYINT(1) NOT NULL DEFAULT 0,
  pointer_contact_handle VARCHAR(190) NULL,
  pointer_contact_verified_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_domain_registration_order_item (order_item_id),
  KEY idx_domain_registration_order (order_id),
  KEY idx_domain_registration_domain (domain)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
