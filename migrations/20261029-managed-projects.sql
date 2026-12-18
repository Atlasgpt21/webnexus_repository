CREATE TABLE IF NOT EXISTS wn_managed_projects (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 customer_id BIGINT UNSIGNED NOT NULL,
 domain_order_id BIGINT UNSIGNED NOT NULL,
 service_order_id BIGINT UNSIGNED NOT NULL,
 total_minor BIGINT UNSIGNED NOT NULL,
 domain_minor BIGINT UNSIGNED NOT NULL,
 evidence VARCHAR(1000) NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_project_domain_order (domain_order_id),
 UNIQUE KEY uq_project_service_order (service_order_id),
 KEY idx_project_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
