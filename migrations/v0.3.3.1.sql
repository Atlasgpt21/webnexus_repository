ALTER TABLE domain_pricing_rules
  ADD COLUMN IF NOT EXISTS minimum_margin DECIMAL(10,2) NOT NULL DEFAULT 3.00 AFTER transfer_markup_pct,
  ADD COLUMN IF NOT EXISTS premium_threshold DECIMAL(10,2) NOT NULL DEFAULT 50.00 AFTER minimum_margin,
  ADD COLUMN IF NOT EXISTS premium_markup_pct DECIMAL(7,2) NOT NULL DEFAULT 15.00 AFTER premium_threshold,
  ADD COLUMN IF NOT EXISTS premium_minimum_margin DECIMAL(10,2) NOT NULL DEFAULT 10.00 AFTER premium_markup_pct;

CREATE TABLE IF NOT EXISTS domain_pricing_core_overrides (
  tld VARCHAR(40) NOT NULL PRIMARY KEY,
  registration_price DECIMAL(10,2) NULL,
  renewal_price DECIMAL(10,2) NULL,
  transfer_price DECIMAL(10,2) NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  updated_by BIGINT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO domain_pricing_core_overrides(tld,registration_price,renewal_price,transfer_price,active) VALUES
('.gr',19.90,24.90,0.00,1),
('.eu',8.90,9.90,NULL,1),
('.com',15.90,17.90,NULL,1),
('.net',16.90,16.90,NULL,1)
ON DUPLICATE KEY UPDATE tld=VALUES(tld);
