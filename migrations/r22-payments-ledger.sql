-- R22: additive, no payment/provider side effects. Run once in phpMyAdmin after backup.
CREATE TABLE IF NOT EXISTS wn_r22_refund_requests (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 payment_id BIGINT UNSIGNED NOT NULL,
 amount_minor BIGINT UNSIGNED NOT NULL,
 currency CHAR(3) NOT NULL DEFAULT 'EUR',
 reason VARCHAR(250) NOT NULL,
 status ENUM('draft','awaiting_approval','approved','submitted','succeeded','failed','cancelled','unknown') NOT NULL DEFAULT 'draft',
 environment ENUM('sandbox','production') NOT NULL DEFAULT 'sandbox',
 provider_refund_id VARCHAR(190) NULL,
 idempotency_key CHAR(64) NOT NULL,
 requested_by BIGINT UNSIGNED NULL,
 approved_by BIGINT UNSIGNED NULL,
 requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 approved_at DATETIME NULL,
 completed_at DATETIME NULL,
 UNIQUE KEY uq_r22_refund_key(idempotency_key),
 UNIQUE KEY uq_r22_provider_refund(provider_refund_id),
 KEY idx_r22_payment(payment_id),
 KEY idx_r22_status(status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS wn_r22_reconciliation_audit (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 payment_id BIGINT UNSIGNED NOT NULL,
 source VARCHAR(40) NOT NULL,
 external_reference VARCHAR(190) NULL,
 gross_minor BIGINT NOT NULL,
 fee_minor BIGINT NOT NULL DEFAULT 0,
 refund_minor BIGINT NOT NULL DEFAULT 0,
 net_minor BIGINT NOT NULL,
 currency CHAR(3) NOT NULL DEFAULT 'EUR',
 state ENUM('matched','mismatch','review') NOT NULL DEFAULT 'review',
 recorded_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_r22_recon_payment(payment_id),
 KEY idx_r22_recon_state(state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
