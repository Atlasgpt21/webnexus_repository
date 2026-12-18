ALTER TABLE domain_pricing ADD COLUMN IF NOT EXISTS provider_registration_cost DECIMAL(10,2) NULL AFTER currency;
ALTER TABLE domain_pricing ADD COLUMN IF NOT EXISTS provider_renewal_cost DECIMAL(10,2) NULL AFTER provider_registration_cost;
ALTER TABLE domain_pricing ADD COLUMN IF NOT EXISTS provider_transfer_cost DECIMAL(10,2) NULL AFTER provider_renewal_cost;
ALTER TABLE domain_pricing ADD COLUMN IF NOT EXISTS provider_min_months SMALLINT UNSIGNED NULL AFTER provider_transfer_cost;
ALTER TABLE domain_pricing ADD COLUMN IF NOT EXISTS provider_max_months SMALLINT UNSIGNED NULL AFTER provider_min_months;
ALTER TABLE domain_pricing ADD COLUMN IF NOT EXISTS provider_synced_at DATETIME NULL AFTER provider_max_months;
