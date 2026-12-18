ALTER TABLE provisioning_jobs ADD COLUMN IF NOT EXISTS started_at DATETIME NULL AFTER last_error;
ALTER TABLE provisioning_jobs ADD COLUMN IF NOT EXISTS finished_at DATETIME NULL AFTER started_at;
ALTER TABLE provisioning_jobs ADD COLUMN IF NOT EXISTS result_json MEDIUMTEXT NULL AFTER finished_at;
ALTER TABLE provisioning_jobs ADD COLUMN IF NOT EXISTS created_by BIGINT UNSIGNED NULL AFTER result_json;
ALTER TABLE provisioning_jobs ADD UNIQUE KEY IF NOT EXISTS uq_provision_item_action (item_id, action, mode);
