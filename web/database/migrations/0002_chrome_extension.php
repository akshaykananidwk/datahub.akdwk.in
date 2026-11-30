<?php
/**
 * Chrome Extension integration (additive, backward compatible).
 *  - extraction_jobs / business_records gain a source channel (WEB | DESKTOP | CHROME_EXTENSION)
 *  - business_records gain provider_place_id for provider-level de-duplication (e.g. Google Place ID)
 *  - extension installations, sessions, logs, versions and job links
 * Reuses users / roles / permissions / extraction_jobs / business_records — no parallel auth or data store.
 */
$T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
"ALTER TABLE extraction_jobs
   ADD COLUMN source_type ENUM('WEB','DESKTOP','CHROME_EXTENSION') NOT NULL DEFAULT 'WEB' AFTER mode,
   ADD KEY ix_jobs_source (tenant_id, source_type)",

"ALTER TABLE business_records
   ADD COLUMN source_type ENUM('WEB','DESKTOP','CHROME_EXTENSION') NOT NULL DEFAULT 'WEB' AFTER source,
   ADD COLUMN provider_place_id VARCHAR(255) NULL AFTER source_ref,
   ADD KEY ix_br_source_type (tenant_id, data_type, source_type),
   ADD KEY ix_br_place (tenant_id, data_type, provider_place_id)",

// existing records processed by desktop agents
"UPDATE business_records SET source_type = 'DESKTOP' WHERE processed_by_device_id IS NOT NULL",

"CREATE TABLE chrome_extension_devices (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
  user_id BIGINT UNSIGNED NOT NULL,
  installation_id CHAR(36) NOT NULL,
  name VARCHAR(120) NOT NULL,
  browser VARCHAR(60) NULL,
  browser_version VARCHAR(40) NULL,
  os VARCHAR(80) NULL,
  extension_version VARCHAR(30) NULL,
  status ENUM('active','revoked') NOT NULL DEFAULT 'active',
  last_seen_at DATETIME NULL,
  last_ip VARCHAR(45) NULL,
  revoked_at DATETIME NULL,
  revoked_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_ext_install (user_id, installation_id),
  KEY ix_ext_status (tenant_id, status, last_seen_at),
  CONSTRAINT fk_ext_dev_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) $T",

"CREATE TABLE chrome_extension_sessions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  access_token_hash CHAR(64) NOT NULL UNIQUE,
  refresh_token_hash CHAR(64) NOT NULL UNIQUE,
  access_expires_at DATETIME NOT NULL,
  refresh_expires_at DATETIME NOT NULL,
  rotated_at DATETIME NULL,
  revoked_at DATETIME NULL,
  last_used_at DATETIME NULL,
  ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_ext_sess_device (device_id, revoked_at),
  CONSTRAINT fk_ext_sess_device FOREIGN KEY (device_id) REFERENCES chrome_extension_devices(id) ON DELETE CASCADE,
  CONSTRAINT fk_ext_sess_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) $T",

"CREATE TABLE chrome_extension_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id BIGINT UNSIGNED NULL,
  user_id BIGINT UNSIGNED NULL,
  level ENUM('info','warning','error') NOT NULL DEFAULT 'info',
  event VARCHAR(60) NOT NULL,
  message VARCHAR(500) NULL,
  extension_version VARCHAR(30) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_ext_logs_device (device_id, id),
  KEY ix_ext_logs_time (created_at),
  CONSTRAINT fk_ext_logs_device FOREIGN KEY (device_id) REFERENCES chrome_extension_devices(id) ON DELETE CASCADE
) $T",

"CREATE TABLE chrome_extension_versions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  version VARCHAR(30) NOT NULL UNIQUE,
  release_notes TEXT NULL,
  download_url VARCHAR(500) NULL,
  sha256 CHAR(64) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  released_at DATETIME NOT NULL,
  created_by BIGINT UNSIGNED NULL
) $T",

"CREATE TABLE chrome_extension_jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id BIGINT UNSIGNED NOT NULL UNIQUE,
  device_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  context_host VARCHAR(120) NULL,
  context_path VARCHAR(500) NULL,
  search_query VARCHAR(255) NULL,
  search_location VARCHAR(200) NULL,
  latitude DECIMAL(9,6) NULL,
  longitude DECIMAL(9,6) NULL,
  zoom DECIMAL(4,1) NULL,
  extension_version VARCHAR(30) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_ext_jobs_device (device_id, id),
  CONSTRAINT fk_ext_jobs_job FOREIGN KEY (job_id) REFERENCES extraction_jobs(id) ON DELETE CASCADE,
  CONSTRAINT fk_ext_jobs_device FOREIGN KEY (device_id) REFERENCES chrome_extension_devices(id) ON DELETE CASCADE
) $T",

"INSERT IGNORE INTO chrome_extension_versions (version, release_notes, download_url, is_active, released_at)
 VALUES ('1.0.0', 'Initial release: login, Google Maps search-context detection, job creation and live job status.', '/extension', 1, NOW())",

"INSERT IGNORE INTO system_settings (setting_key, setting_value, updated_at) VALUES ('extension.min_version', '1.0.0', NOW())",

// permission for the new admin menu; granted to existing administrator roles on upgrade
"INSERT IGNORE INTO permissions (slug, name, group_name) VALUES ('extension.manage', 'Manage Chrome extension installations', 'Devices')",
"INSERT IGNORE INTO role_permissions (role_id, permission_id)
   SELECT r.id, p.id FROM roles r JOIN permissions p ON p.slug = 'extension.manage' WHERE r.slug IN ('admin')",
];
