
CREATE TABLE IF NOT EXISTS financial_transactions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, order_id BIGINT UNSIGNED NULL, invoice_id BIGINT UNSIGNED NULL, user_id BIGINT UNSIGNED NULL,
  category VARCHAR(30) NOT NULL DEFAULT 'domain', transaction_type VARCHAR(30) NOT NULL DEFAULT 'sale', reference VARCHAR(190) NULL, currency CHAR(3) NOT NULL DEFAULT 'EUR',
  gross_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00, vat_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00, provider_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  payment_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00, margin_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00, status VARCHAR(20) NOT NULL DEFAULT 'paid',
  occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_financial_occurred (occurred_at), KEY idx_financial_status (status), KEY idx_financial_category (category), KEY idx_financial_order (order_id), KEY idx_financial_invoice (invoice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE domain_pricing_rules ADD COLUMN IF NOT EXISTS free_transfer_service_fee DECIMAL(10,2) NOT NULL DEFAULT 4.90 AFTER transfer_markup_pct;
UPDATE domain_pricing_core_overrides c JOIN domain_pricing d ON d.tld=c.tld SET c.transfer_price=4.90 WHERE c.tld='.gr' AND COALESCE(c.transfer_price,0)=0 AND COALESCE(d.provider_transfer_cost,0)=0;
UPDATE domain_pricing SET transfer_price=4.90 WHERE COALESCE(provider_transfer_cost,0)=0 AND COALESCE(transfer_price,0)=0 AND COALESCE(pricing_source,'engine')='engine';
CREATE TABLE IF NOT EXISTS customer_profiles (
 user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, customer_type ENUM('individual','business') NOT NULL DEFAULT 'individual', company_name VARCHAR(190) NULL,
 tax_id VARCHAR(40) NULL, tax_country CHAR(2) NOT NULL DEFAULT 'GR', vat_status VARCHAR(30) NULL, phone VARCHAR(50) NULL,
 address_line1 VARCHAR(190) NULL, address_line2 VARCHAR(190) NULL, city VARCHAR(100) NULL, postal_code VARCHAR(30) NULL, country_code CHAR(2) NOT NULL DEFAULT 'GR',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS order_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id BIGINT UNSIGNED NOT NULL, item_type VARCHAR(30) NOT NULL, description VARCHAR(255) NOT NULL,
 reference VARCHAR(253) NULL, quantity INT UNSIGNED NOT NULL DEFAULT 1, unit_gross DECIMAL(12,2) NOT NULL DEFAULT 0, vat_pct DECIMAL(5,2) NOT NULL DEFAULT 24,
 provider_cost DECIMAL(12,2) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_order_items_order(order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS currency CHAR(3) NOT NULL DEFAULT 'EUR' AFTER total, ADD COLUMN IF NOT EXISTS payment_status VARCHAR(30) NOT NULL DEFAULT 'unpaid' AFTER status, ADD COLUMN IF NOT EXISTS provisioning_status VARCHAR(30) NOT NULL DEFAULT 'not_started' AFTER payment_status;
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS net_total DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER total, ADD COLUMN IF NOT EXISTS vat_total DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER net_total;
CREATE TABLE IF NOT EXISTS payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id BIGINT UNSIGNED NULL, invoice_id BIGINT UNSIGNED NULL, user_id BIGINT UNSIGNED NULL,
 gateway VARCHAR(30) NOT NULL, gateway_reference VARCHAR(190) NULL, amount DECIMAL(12,2) NOT NULL DEFAULT 0, fee_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
 currency CHAR(3) NOT NULL DEFAULT 'EUR', status VARCHAR(30) NOT NULL DEFAULT 'pending', mode ENUM('test','live') NOT NULL DEFAULT 'test', paid_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_payments_order(order_id), KEY idx_payments_status(status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS payment_gateways (
 gateway VARCHAR(30) NOT NULL PRIMARY KEY, enabled TINYINT(1) NOT NULL DEFAULT 0, mode ENUM('test','live') NOT NULL DEFAULT 'test', display_name VARCHAR(80) NOT NULL,
 config_encrypted MEDIUMTEXT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO payment_gateways(gateway,enabled,mode,display_name) VALUES ('revolut',0,'test','Revolut Merchant'),('viva',0,'test','Viva.com / IRIS'),('bank',0,'test','Bank transfer') ON DUPLICATE KEY UPDATE gateway=VALUES(gateway);
ALTER TABLE hosting_packages ADD COLUMN IF NOT EXISTS provider_cost_monthly DECIMAL(10,2) NULL AFTER price_monthly, ADD COLUMN IF NOT EXISTS price_yearly DECIMAL(10,2) NULL AFTER provider_cost_monthly, ADD COLUMN IF NOT EXISTS vat_pct DECIMAL(5,2) NOT NULL DEFAULT 24 AFTER price_yearly, ADD COLUMN IF NOT EXISTS sync_status VARCHAR(30) NOT NULL DEFAULT 'manual' AFTER active;
CREATE TABLE IF NOT EXISTS provisioning_jobs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id BIGINT UNSIGNED NULL, item_id BIGINT UNSIGNED NULL, provider VARCHAR(30) NOT NULL, action VARCHAR(40) NOT NULL,
 payload_json MEDIUMTEXT NULL, status VARCHAR(30) NOT NULL DEFAULT 'queued', mode ENUM('test','live') NOT NULL DEFAULT 'test', attempts INT UNSIGNED NOT NULL DEFAULT 0,
 last_error VARCHAR(500) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_provision_status(status), KEY idx_provision_order(order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS automation_runs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, job_name VARCHAR(100) NOT NULL, status VARCHAR(30) NOT NULL, message VARCHAR(500) NULL,
 started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, finished_at DATETIME NULL, KEY idx_automation_job(job_name), KEY idx_automation_started(started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS transfer_fee_waived TINYINT(1) NOT NULL DEFAULT 0 AFTER provider_cost, ADD COLUMN IF NOT EXISTS transfer_fee_original_gross DECIMAL(12,2) NULL AFTER transfer_fee_waived, ADD COLUMN IF NOT EXISTS transfer_fee_waive_reason VARCHAR(255) NULL AFTER transfer_fee_original_gross, ADD COLUMN IF NOT EXISTS transfer_fee_waived_by BIGINT UNSIGNED NULL AFTER transfer_fee_waive_reason, ADD COLUMN IF NOT EXISTS transfer_fee_waived_at DATETIME NULL AFTER transfer_fee_waived_by;
CREATE TABLE IF NOT EXISTS domain_watchlist (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, domain_name VARCHAR(253) NOT NULL UNIQUE, current_provider VARCHAR(120) NULL, expires_at DATE NULL,
 expiry_source VARCHAR(30) NOT NULL DEFAULT 'manual', last_checked_at DATETIME NULL, last_check_status VARCHAR(30) NULL, last_check_message VARCHAR(255) NULL,
 status ENUM('watching','transfer_ready','transferred','ignored') NOT NULL DEFAULT 'watching', notes VARCHAR(500) NULL,
 created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_watch_expiry(expires_at), KEY idx_watch_status(status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS provider_price_changes (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, provider VARCHAR(30) NOT NULL DEFAULT 'pointer', tld VARCHAR(64) NOT NULL, price_type ENUM('registration','renewal','transfer') NOT NULL,
 old_price DECIMAL(10,2) NULL, new_price DECIMAL(10,2) NULL, detected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, reviewed_at DATETIME NULL, reviewed_by BIGINT UNSIGNED NULL,
 KEY idx_price_changes_reviewed(reviewed_at), KEY idx_price_changes_detected(detected_at), KEY idx_price_changes_tld(tld)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS portal_notifications (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, notification_type VARCHAR(40) NOT NULL, severity ENUM('info','warning','danger','success') NOT NULL DEFAULT 'info',
 title VARCHAR(190) NOT NULL, message VARCHAR(500) NOT NULL, link_url VARCHAR(255) NULL, dedupe_key VARCHAR(190) NULL, is_read TINYINT(1) NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, read_at DATETIME NULL, UNIQUE KEY uq_notification_dedupe(dedupe_key), KEY idx_notifications_read(is_read,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS provider_sync_state (
 provider VARCHAR(30) NOT NULL, sync_type VARCHAR(40) NOT NULL, last_run_at DATETIME NULL, last_status VARCHAR(30) NULL, last_message VARCHAR(255) NULL,
 PRIMARY KEY(provider,sync_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE domain_watchlist MODIFY COLUMN status ENUM('watching','needs_attention','transfer_ready','transferred','ignored') NOT NULL DEFAULT 'watching';
ALTER TABLE domain_watchlist ADD COLUMN IF NOT EXISTS transfer_days_before INT UNSIGNED NOT NULL DEFAULT 30 AFTER expires_at, ADD COLUMN IF NOT EXISTS official_lookup_url VARCHAR(255) NULL AFTER expiry_source;
