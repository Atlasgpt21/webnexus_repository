CREATE TABLE IF NOT EXISTS wn_bank_receipt_allocations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 receipt_id BIGINT UNSIGNED NOT NULL,
 order_id BIGINT UNSIGNED NOT NULL,
 customer_id BIGINT UNSIGNED NOT NULL,
 credit_reference VARCHAR(190) NOT NULL,
 amount_minor BIGINT UNSIGNED NOT NULL,
 evidence VARCHAR(2000) NOT NULL,
 confirmed_by BIGINT UNSIGNED NOT NULL,
 confirmed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_receipt_order (receipt_id,order_id),
 UNIQUE KEY uq_allocation_credit (credit_reference),
 KEY idx_allocation_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
