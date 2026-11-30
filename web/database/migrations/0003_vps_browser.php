<?php
/**
 * VPS Remote Browser (additive, backward compatible).
 * A VPS is a device of type 'vps' in the existing device system (same pairing, signed requests,
 * token rotation, revocation). Browser jobs are extraction_jobs with source_type VPS_BROWSER.
 */
$T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
"ALTER TABLE desktop_devices
   ADD COLUMN device_type ENUM('desktop','vps') NOT NULL DEFAULT 'desktop' AFTER tenant_id,
   ADD COLUMN disk_percent DECIMAL(5,1) NULL AFTER ram_used_mb,
   ADD COLUMN meta JSON NULL AFTER last_error,
   ADD KEY ix_devices_type (tenant_id, device_type, status)",

"ALTER TABLE device_pairing_codes ADD COLUMN device_type ENUM('desktop','vps') NOT NULL DEFAULT 'desktop' AFTER tenant_id",

"ALTER TABLE extraction_jobs MODIFY COLUMN source_type ENUM('WEB','DESKTOP','CHROME_EXTENSION','VPS_BROWSER') NOT NULL DEFAULT 'WEB'",
"ALTER TABLE business_records MODIFY COLUMN source_type ENUM('WEB','DESKTOP','CHROME_EXTENSION','VPS_BROWSER') NOT NULL DEFAULT 'WEB'",

"CREATE TABLE browser_jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id BIGINT UNSIGNED NOT NULL UNIQUE,
  device_id BIGINT UNSIGNED NOT NULL,
  workflow ENUM('open_url','google_maps_search','page_check') NOT NULL,
  command VARCHAR(500) NOT NULL,
  start_url VARCHAR(1000) NOT NULL,
  browser_session_id CHAR(36) NULL,
  steps JSON NOT NULL,
  current_step VARCHAR(40) NULL,
  current_url VARCHAR(1000) NULL,
  http_status SMALLINT UNSIGNED NULL,
  result JSON NULL,
  timeout_seconds INT UNSIGNED NOT NULL DEFAULT 60,
  max_retries INT UNSIGNED NOT NULL DEFAULT 2,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY ix_bj_device (device_id),
  CONSTRAINT fk_bj_job FOREIGN KEY (job_id) REFERENCES extraction_jobs(id) ON DELETE CASCADE,
  CONSTRAINT fk_bj_device FOREIGN KEY (device_id) REFERENCES desktop_devices(id) ON DELETE CASCADE
) $T",

"CREATE TABLE browser_screenshots (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  job_id BIGINT UNSIGNED NOT NULL,
  device_id BIGINT UNSIGNED NOT NULL,
  step VARCHAR(40) NOT NULL,
  path VARCHAR(300) NOT NULL,
  mime VARCHAR(30) NOT NULL,
  size_bytes INT UNSIGNED NOT NULL,
  width INT UNSIGNED NULL,
  height INT UNSIGNED NULL,
  url VARCHAR(1000) NULL,
  sha256 CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  KEY ix_bs_job (job_id, id),
  CONSTRAINT fk_bs_job FOREIGN KEY (job_id) REFERENCES extraction_jobs(id) ON DELETE CASCADE,
  CONSTRAINT fk_bs_device FOREIGN KEY (device_id) REFERENCES desktop_devices(id) ON DELETE CASCADE
) $T",

"INSERT IGNORE INTO system_settings (setting_key, setting_value, updated_at) VALUES
  ('vps.headless', '1', NOW()), ('vps.browser_timeout', '60', NOW()), ('vps.max_concurrent_jobs', '1', NOW()),
  ('vps.retry_count', '2', NOW()), ('vps.screenshot_full_page', '0', NOW()), ('vps.screenshot_quality', '80', NOW()),
  ('vps.session_cleanup', '1', NOW()), ('vps.auto_restart', '1', NOW()), ('vps.auto_update_browser', '0', NOW()),
  ('vps.screenshot_retention_days', '30', NOW()),
  ('vps.allowed_domains', 'google.com\nwww.google.com\nmaps.google.com\nexample.com\nwww.example.com\ndatahub.akdwk.in', NOW())",

"INSERT IGNORE INTO permissions (slug, name, group_name) VALUES ('vps.view', 'View VPS browsers and browser jobs', 'Devices'), ('vps.manage', 'Run browser jobs and control VPS workers', 'Devices')",
"INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.slug IN ('vps.view','vps.manage') WHERE r.slug = 'admin'",
"INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.slug = 'vps.view' WHERE r.slug IN ('operator','viewer')",
"INSERT IGNORE INTO scheduled_jobs (name, handler, interval_seconds, is_enabled, next_run_at) VALUES ('prune_screenshots', 'prune_screenshots', 3600, 1, NOW())",
];
