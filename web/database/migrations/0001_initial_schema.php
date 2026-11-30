<?php
/**
 * AK DataHub — initial schema. Versioned migration; each statement runs in order.
 * MySQL 8.0+ / MariaDB 10.6+. All tables InnoDB utf8mb4.
 */
$T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

return [
"CREATE TABLE tenants (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  slug VARCHAR(80) NOT NULL UNIQUE,
  status ENUM('active','suspended') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL
) $T",

"CREATE TABLE users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  theme ENUM('light','dark','auto') NOT NULL DEFAULT 'auto',
  failed_logins INT UNSIGNED NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  last_login_at DATETIME NULL,
  last_login_ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_users_email (email),
  KEY ix_users_tenant (tenant_id),
  CONSTRAINT fk_users_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) $T",

"CREATE TABLE roles (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(60) NOT NULL UNIQUE,
  name VARCHAR(100) NOT NULL,
  description VARCHAR(255) NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL
) $T",

"CREATE TABLE permissions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(80) NOT NULL UNIQUE,
  name VARCHAR(120) NOT NULL,
  group_name VARCHAR(60) NOT NULL
) $T",

"CREATE TABLE role_permissions (
  role_id BIGINT UNSIGNED NOT NULL,
  permission_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  CONSTRAINT fk_rp_perm FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) $T",

"CREATE TABLE user_roles (
  user_id BIGINT UNSIGNED NOT NULL,
  role_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, role_id),
  CONSTRAINT fk_ur_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ur_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
) $T",

"CREATE TABLE api_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  type ENUM('access','refresh') NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  last_used_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY ix_api_tokens_user (user_id),
  CONSTRAINT fk_api_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) $T",

"CREATE TABLE categories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(140) NOT NULL,
  description VARCHAR(500) NULL,
  icon VARCHAR(60) NULL,
  search_keywords VARCHAR(500) NULL,
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_categories_slug (tenant_id, slug),
  CONSTRAINT fk_categories_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) $T",

"CREATE TABLE subcategories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  category_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(140) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_subcategories_slug (category_id, slug),
  CONSTRAINT fk_subcategories_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
) $T",

"CREATE TABLE locations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
  country VARCHAR(80) NOT NULL DEFAULT 'India',
  state VARCHAR(80) NOT NULL,
  district VARCHAR(80) NULL,
  city VARCHAR(80) NOT NULL,
  postal_code VARCHAR(12) NULL,
  latitude DECIMAL(9,6) NULL,
  longitude DECIMAL(9,6) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  deleted_at DATETIME NULL,
  UNIQUE KEY uq_locations_city (tenant_id, country, state, city),
  KEY ix_locations_state (state)
) $T",

"CREATE TABLE mock_businesses (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source_ref VARCHAR(40) NOT NULL UNIQUE,
  category_id BIGINT UNSIGNED NULL,
  category_name VARCHAR(120) NOT NULL,
  subcategory VARCHAR(120) NULL,
  name VARCHAR(200) NOT NULL,
  address VARCHAR(400) NULL,
  phone VARCHAR(40) NULL,
  website VARCHAR(255) NULL,
  rating DECIMAL(2,1) NULL,
  review_count INT UNSIGNED NULL,
  city VARCHAR(80) NULL,
  district VARCHAR(80) NULL,
  state VARCHAR(80) NULL,
  country VARCHAR(80) NULL DEFAULT 'India',
  postal_code VARCHAR(12) NULL,
  latitude DECIMAL(9,6) NULL,
  longitude DECIMAL(9,6) NULL,
  business_status VARCHAR(30) NOT NULL DEFAULT 'OPERATIONAL',
  keywords VARCHAR(500) NULL,
  origin ENUM('generated','csv_import','json_import') NOT NULL DEFAULT 'generated',
  import_batch VARCHAR(40) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_mock_category (category_id),
  KEY ix_mock_city (city),
  KEY ix_mock_state (state),
  CONSTRAINT fk_mock_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
) $T",

"CREATE TABLE desktop_devices (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
  name VARCHAR(120) NOT NULL,
  hostname VARCHAR(120) NULL,
  os VARCHAR(160) NULL,
  agent_version VARCHAR(30) NULL,
  machine_fingerprint CHAR(64) NULL,
  status ENUM('online','offline','revoked') NOT NULL DEFAULT 'offline',
  worker_status VARCHAR(20) NULL,
  cpu_percent DECIMAL(5,1) NULL,
  ram_percent DECIMAL(5,1) NULL,
  ram_used_mb INT UNSIGNED NULL,
  current_job_id BIGINT UNSIGNED NULL,
  uptime_seconds INT UNSIGNED NULL,
  last_error VARCHAR(500) NULL,
  last_heartbeat_at DATETIME NULL,
  last_ip VARCHAR(45) NULL,
  signing_secret_enc TEXT NOT NULL,
  paired_by BIGINT UNSIGNED NULL,
  paired_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  deleted_at DATETIME NULL,
  KEY ix_devices_status (status),
  CONSTRAINT fk_devices_user FOREIGN KEY (paired_by) REFERENCES users(id) ON DELETE SET NULL
) $T",

"CREATE TABLE device_pairing_codes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
  code_hash CHAR(64) NOT NULL UNIQUE,
  code_hint CHAR(4) NOT NULL,
  created_by BIGINT UNSIGNED NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  used_by_device_id BIGINT UNSIGNED NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  CONSTRAINT fk_pair_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_pair_device FOREIGN KEY (used_by_device_id) REFERENCES desktop_devices(id) ON DELETE SET NULL
) $T",

"CREATE TABLE device_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id BIGINT UNSIGNED NOT NULL,
  type ENUM('access','refresh') NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  rotated_at DATETIME NULL,
  last_used_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY ix_device_tokens_device (device_id, type),
  CONSTRAINT fk_device_tokens_device FOREIGN KEY (device_id) REFERENCES desktop_devices(id) ON DELETE CASCADE
) $T",

"CREATE TABLE device_nonces (
  device_id BIGINT UNSIGNED NOT NULL,
  nonce CHAR(32) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (device_id, nonce),
  KEY ix_nonces_created (created_at),
  CONSTRAINT fk_nonces_device FOREIGN KEY (device_id) REFERENCES desktop_devices(id) ON DELETE CASCADE
) $T",

"CREATE TABLE device_heartbeats (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id BIGINT UNSIGNED NOT NULL,
  worker_status VARCHAR(20) NULL,
  cpu_percent DECIMAL(5,1) NULL,
  ram_percent DECIMAL(5,1) NULL,
  ram_used_mb INT UNSIGNED NULL,
  current_job_id BIGINT UNSIGNED NULL,
  agent_version VARCHAR(30) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_hb_device_time (device_id, created_at),
  KEY ix_hb_time (created_at),
  CONSTRAINT fk_hb_device FOREIGN KEY (device_id) REFERENCES desktop_devices(id) ON DELETE CASCADE
) $T",

"CREATE TABLE device_commands (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id BIGINT UNSIGNED NOT NULL,
  type VARCHAR(40) NOT NULL,
  payload JSON NULL,
  status ENUM('pending','sent','done','failed','expired') NOT NULL DEFAULT 'pending',
  message VARCHAR(500) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  sent_at DATETIME NULL,
  acked_at DATETIME NULL,
  KEY ix_cmd_device_status (device_id, status),
  CONSTRAINT fk_cmd_device FOREIGN KEY (device_id) REFERENCES desktop_devices(id) ON DELETE CASCADE
) $T",

"CREATE TABLE extraction_jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
  name VARCHAR(200) NOT NULL,
  mode ENUM('demo','live') NOT NULL DEFAULT 'demo',
  provider VARCHAR(40) NOT NULL DEFAULT 'mock',
  category_id BIGINT UNSIGNED NULL,
  keyword VARCHAR(200) NULL,
  business_name VARCHAR(200) NULL,
  location_text VARCHAR(300) NULL,
  params JSON NOT NULL,
  result_limit INT UNSIGNED NOT NULL DEFAULT 100,
  execution_target ENUM('agent','server') NOT NULL DEFAULT 'agent',
  assigned_device_id BIGINT UNSIGNED NULL,
  claimed_by_device_id BIGINT UNSIGNED NULL,
  status ENUM('queued','running','paused','completed','failed','cancelled') NOT NULL DEFAULT 'queued',
  total_records INT UNSIGNED NOT NULL DEFAULT 0,
  processed_records INT UNSIGNED NOT NULL DEFAULT 0,
  failed_records INT UNSIGNED NOT NULL DEFAULT 0,
  duplicate_records INT UNSIGNED NOT NULL DEFAULT 0,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts INT UNSIGNED NOT NULL DEFAULT 3,
  error_message VARCHAR(1000) NULL,
  dedupe_key CHAR(64) NULL,
  claimed_at DATETIME NULL,
  last_activity_at DATETIME NULL,
  started_at DATETIME NULL,
  completed_at DATETIME NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL,
  deleted_at DATETIME NULL,
  KEY ix_jobs_status (status, execution_target),
  KEY ix_jobs_created (created_at),
  KEY ix_jobs_device (claimed_by_device_id),
  KEY ix_jobs_dedupe (dedupe_key, status),
  CONSTRAINT fk_jobs_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL,
  CONSTRAINT fk_jobs_assigned FOREIGN KEY (assigned_device_id) REFERENCES desktop_devices(id) ON DELETE SET NULL,
  CONSTRAINT fk_jobs_claimed FOREIGN KEY (claimed_by_device_id) REFERENCES desktop_devices(id) ON DELETE SET NULL,
  CONSTRAINT fk_jobs_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) $T",

"CREATE TABLE extraction_job_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id BIGINT UNSIGNED NOT NULL,
  seq INT UNSIGNED NOT NULL,
  source_ref VARCHAR(80) NOT NULL,
  payload JSON NOT NULL,
  status ENUM('pending','leased','done','failed') NOT NULL DEFAULT 'pending',
  batch_id CHAR(36) NULL,
  leased_to_device_id BIGINT UNSIGNED NULL,
  leased_at DATETIME NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  error VARCHAR(255) NULL,
  UNIQUE KEY uq_items_job_seq (job_id, seq),
  KEY ix_items_job_status (job_id, status),
  KEY ix_items_batch (batch_id),
  CONSTRAINT fk_items_job FOREIGN KEY (job_id) REFERENCES extraction_jobs(id) ON DELETE CASCADE
) $T",

"CREATE TABLE extraction_job_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id BIGINT UNSIGNED NOT NULL,
  level ENUM('debug','info','warning','error') NOT NULL DEFAULT 'info',
  message VARCHAR(1000) NOT NULL,
  context JSON NULL,
  device_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY ix_job_logs_job (job_id, id),
  CONSTRAINT fk_job_logs_job FOREIGN KEY (job_id) REFERENCES extraction_jobs(id) ON DELETE CASCADE
) $T",

"CREATE TABLE business_records (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
  job_id BIGINT UNSIGNED NULL,
  category_id BIGINT UNSIGNED NULL,
  name VARCHAR(200) NOT NULL,
  category_name VARCHAR(120) NULL,
  address VARCHAR(400) NULL,
  phone VARCHAR(40) NULL,
  website VARCHAR(255) NULL,
  rating DECIMAL(2,1) NULL,
  review_count INT UNSIGNED NULL,
  city VARCHAR(80) NULL,
  state VARCHAR(80) NULL,
  country VARCHAR(80) NULL,
  postal_code VARCHAR(12) NULL,
  latitude DECIMAL(9,6) NULL,
  longitude DECIMAL(9,6) NULL,
  business_status VARCHAR(30) NULL,
  source VARCHAR(40) NOT NULL DEFAULT 'mock',
  source_ref VARCHAR(80) NULL,
  data_type ENUM('DEMO','LIVE') NOT NULL DEFAULT 'DEMO',
  dedupe_hash CHAR(40) NOT NULL,
  is_duplicate TINYINT(1) NOT NULL DEFAULT 0,
  duplicate_of BIGINT UNSIGNED NULL,
  processed_by_device_id BIGINT UNSIGNED NULL,
  extracted_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  KEY ix_br_type (tenant_id, data_type, deleted_at),
  KEY ix_br_job (job_id),
  KEY ix_br_category (category_id),
  KEY ix_br_city (city),
  KEY ix_br_dedupe (tenant_id, data_type, dedupe_hash),
  KEY ix_br_extracted (extracted_at),
  FULLTEXT KEY ft_br_search (name, address, city),
  CONSTRAINT fk_br_job FOREIGN KEY (job_id) REFERENCES extraction_jobs(id) ON DELETE SET NULL,
  CONSTRAINT fk_br_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
) $T",

"CREATE TABLE export_jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
  user_id BIGINT UNSIGNED NULL,
  format ENUM('csv','xlsx','json') NOT NULL,
  scope VARCHAR(30) NOT NULL,
  filters JSON NULL,
  status ENUM('queued','running','completed','failed') NOT NULL DEFAULT 'queued',
  total_rows INT UNSIGNED NOT NULL DEFAULT 0,
  error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  started_at DATETIME NULL,
  completed_at DATETIME NULL,
  KEY ix_export_user (user_id, created_at),
  CONSTRAINT fk_export_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) $T",

"CREATE TABLE exported_files (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  export_job_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  filename VARCHAR(200) NOT NULL,
  path VARCHAR(300) NOT NULL,
  mime VARCHAR(100) NOT NULL,
  size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  sha256 CHAR(64) NULL,
  download_token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  download_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  deleted_at DATETIME NULL,
  CONSTRAINT fk_files_export FOREIGN KEY (export_job_id) REFERENCES export_jobs(id) ON DELETE CASCADE
) $T",

"CREATE TABLE api_configurations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(40) NOT NULL UNIQUE,
  name VARCHAR(100) NOT NULL,
  is_enabled TINYINT(1) NOT NULL DEFAULT 0,
  api_key_enc TEXT NULL,
  settings JSON NULL,
  daily_quota INT UNSIGNED NULL,
  updated_by BIGINT UNSIGNED NULL,
  updated_at DATETIME NULL,
  created_at DATETIME NOT NULL
) $T",

"CREATE TABLE api_usage_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(40) NOT NULL,
  endpoint VARCHAR(200) NOT NULL,
  status_code INT NULL,
  cost_units INT UNSIGNED NOT NULL DEFAULT 1,
  job_id BIGINT UNSIGNED NULL,
  duration_ms INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  KEY ix_usage_provider_time (provider, created_at)
) $T",

"CREATE TABLE update_configurations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  repo_url VARCHAR(255) NULL,
  repo_owner VARCHAR(100) NULL,
  repo_name VARCHAR(100) NULL,
  branch VARCHAR(100) NOT NULL DEFAULT 'main',
  token_enc TEXT NULL,
  release_asset_pattern VARCHAR(120) NOT NULL DEFAULT 'akdatahub-web-*.zip',
  public_key VARCHAR(100) NULL,
  current_version VARCHAR(30) NULL,
  latest_version VARCHAR(30) NULL,
  latest_info JSON NULL,
  last_checked_at DATETIME NULL,
  updated_at DATETIME NULL
) $T",

"CREATE TABLE backups (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  type ENUM('files','database','full') NOT NULL,
  reason ENUM('manual','pre_update','scheduled','pre_restore') NOT NULL DEFAULT 'manual',
  app_version VARCHAR(30) NULL,
  files_path VARCHAR(300) NULL,
  db_path VARCHAR(300) NULL,
  size_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
  sha256 VARCHAR(140) NULL,
  encrypted TINYINT(1) NOT NULL DEFAULT 1,
  status ENUM('running','completed','failed') NOT NULL DEFAULT 'running',
  error VARCHAR(500) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  restored_at DATETIME NULL,
  deleted_at DATETIME NULL
) $T",

"CREATE TABLE update_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  uuid CHAR(36) NOT NULL UNIQUE,
  from_version VARCHAR(30) NULL,
  to_version VARCHAR(30) NULL,
  commit_sha VARCHAR(64) NULL,
  commit_message VARCHAR(500) NULL,
  status ENUM('running','success','failed','rolled_back') NOT NULL DEFAULT 'running',
  backup_id BIGINT UNSIGNED NULL,
  steps JSON NULL,
  migrations_applied JSON NULL,
  health_check JSON NULL,
  rollback_details TEXT NULL,
  error_log TEXT NULL,
  started_by BIGINT UNSIGNED NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  CONSTRAINT fk_uh_backup FOREIGN KEY (backup_id) REFERENCES backups(id) ON DELETE SET NULL
) $T",

"CREATE TABLE agent_releases (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  version VARCHAR(30) NOT NULL UNIQUE,
  download_url VARCHAR(500) NOT NULL,
  sha256 CHAR(64) NOT NULL,
  signature VARCHAR(200) NOT NULL,
  notes TEXT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL
) $T",

"CREATE TABLE system_settings (
  setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
  setting_value TEXT NULL,
  updated_at DATETIME NULL
) $T",

"CREATE TABLE audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
  user_id BIGINT UNSIGNED NULL,
  device_id BIGINT UNSIGNED NULL,
  action VARCHAR(100) NOT NULL,
  entity_type VARCHAR(60) NULL,
  entity_id VARCHAR(64) NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  details JSON NULL,
  created_at DATETIME NOT NULL,
  KEY ix_audit_time (created_at),
  KEY ix_audit_action (action),
  KEY ix_audit_user (user_id)
) $T",

"CREATE TABLE system_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  level VARCHAR(12) NOT NULL,
  channel VARCHAR(50) NOT NULL,
  message VARCHAR(1000) NOT NULL,
  context JSON NULL,
  created_at DATETIME NOT NULL,
  KEY ix_syslog_time (created_at),
  KEY ix_syslog_level (level)
) $T",

"CREATE TABLE notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL DEFAULT 1,
  user_id BIGINT UNSIGNED NULL,
  type ENUM('info','success','warning','error') NOT NULL DEFAULT 'info',
  title VARCHAR(160) NOT NULL,
  message VARCHAR(1000) NULL,
  link VARCHAR(255) NULL,
  read_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY ix_notif_user (user_id, read_at),
  CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) $T",

"CREATE TABLE notification_reads (
  notification_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  read_at DATETIME NOT NULL,
  PRIMARY KEY (notification_id, user_id),
  CONSTRAINT fk_nr_notif FOREIGN KEY (notification_id) REFERENCES notifications(id) ON DELETE CASCADE,
  CONSTRAINT fk_nr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) $T",

"CREATE TABLE queue_jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  queue VARCHAR(40) NOT NULL DEFAULT 'default',
  handler VARCHAR(60) NOT NULL,
  payload JSON NOT NULL,
  status ENUM('pending','running','done','failed','cancelled') NOT NULL DEFAULT 'pending',
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts INT UNSIGNED NOT NULL DEFAULT 3,
  unique_key VARCHAR(120) NULL,
  available_at DATETIME NOT NULL,
  reserved_at DATETIME NULL,
  reserved_by VARCHAR(80) NULL,
  timeout_seconds INT UNSIGNED NOT NULL DEFAULT 600,
  error TEXT NULL,
  created_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  UNIQUE KEY uq_queue_unique (unique_key),
  KEY ix_queue_pick (queue, status, available_at)
) $T",

"CREATE TABLE scheduled_jobs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE,
  handler VARCHAR(60) NOT NULL,
  interval_seconds INT UNSIGNED NOT NULL,
  is_enabled TINYINT(1) NOT NULL DEFAULT 1,
  last_run_at DATETIME NULL,
  next_run_at DATETIME NULL,
  last_status VARCHAR(20) NULL,
  last_error VARCHAR(500) NULL,
  last_duration_ms INT UNSIGNED NULL
) $T",

"CREATE TABLE worker_heartbeats (
  worker_id VARCHAR(80) NOT NULL PRIMARY KEY,
  hostname VARCHAR(120) NULL,
  pid INT UNSIGNED NULL,
  status VARCHAR(20) NOT NULL,
  jobs_processed INT UNSIGNED NOT NULL DEFAULT 0,
  started_at DATETIME NOT NULL,
  last_seen_at DATETIME NOT NULL
) $T",

"CREATE TABLE rate_limits (
  rl_key CHAR(64) NOT NULL PRIMARY KEY,
  window_start INT UNSIGNED NOT NULL,
  hits INT UNSIGNED NOT NULL DEFAULT 0
) $T",

"CREATE TABLE dev_tasks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  phase_no INT UNSIGNED NOT NULL,
  phase VARCHAR(100) NOT NULL,
  module VARCHAR(100) NOT NULL,
  title VARCHAR(255) NOT NULL,
  status ENUM('pending','in_progress','done','tested','blocked') NOT NULL DEFAULT 'pending',
  estimate_hours DECIMAL(5,1) NOT NULL DEFAULT 1.0,
  evidence VARCHAR(500) NULL,
  completed_at DATETIME NULL,
  updated_at DATETIME NULL,
  KEY ix_dev_phase (phase_no)
) $T",
];
