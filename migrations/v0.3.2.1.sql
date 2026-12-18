CREATE TABLE IF NOT EXISTS domain_pricing (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tld VARCHAR(40) NOT NULL,
  registration_price DECIMAL(10,2) NULL,
  renewal_price DECIMAL(10,2) NULL,
  transfer_price DECIMAL(10,2) NULL,
  billing_period_months SMALLINT UNSIGNED NULL,
  currency CHAR(3) NOT NULL DEFAULT 'EUR',
  active TINYINT(1) NOT NULL DEFAULT 1,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_domain_pricing_tld (tld),
  KEY idx_domain_pricing_active (active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO domain_pricing (tld, currency, active) VALUES
('.gr','EUR',1),('.eu','EUR',1),('.com','EUR',1),('.net','EUR',1);
