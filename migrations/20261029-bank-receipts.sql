CREATE TABLE IF NOT EXISTS wn_bank_receipts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 customer_id BIGINT UNSIGNED NOT NULL,
 bank_reference VARCHAR(190) NOT NULL,
 amount_minor BIGINT UNSIGNED NOT NULL,
 credited_on DATE NOT NULL,
 evidence VARCHAR(2000) NOT NULL,
 confirmed_by BIGINT UNSIGNED NOT NULL,
 confirmed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_receipt_reference (bank_reference),
 KEY idx_receipt_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
