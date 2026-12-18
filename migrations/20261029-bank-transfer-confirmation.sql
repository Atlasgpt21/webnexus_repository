CREATE TABLE IF NOT EXISTS wn_bank_transfer_credits (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 order_id BIGINT UNSIGNED NOT NULL,
 payment_id BIGINT UNSIGNED NOT NULL,
 customer_id BIGINT UNSIGNED NOT NULL,
 bank_reference VARCHAR(190) NOT NULL,
 amount_minor BIGINT UNSIGNED NOT NULL,
 credited_on DATE NOT NULL,
 evidence VARCHAR(2000) NOT NULL,
 confirmed_by BIGINT UNSIGNED NOT NULL,
 confirmed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_bank_credit_reference (bank_reference),
 KEY idx_bank_credit_order (order_id),
 KEY idx_bank_credit_payment (payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
