CREATE TABLE IF NOT EXISTS roles (
  id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(32) NOT NULL,
  description VARCHAR(255) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_roles_name (name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS users (
  id CHAR(36) NOT NULL,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NULL,
  password_hash VARCHAR(255) NULL,
  organization VARCHAR(190) NULL,
  plantation_name VARCHAR(190) NULL,
  plantation_location VARCHAR(190) NULL,
  role_id SMALLINT UNSIGNED NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS restoration_projects (
  id CHAR(36) NOT NULL,
  name VARCHAR(190) NOT NULL,
  description TEXT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS restoration_sites (
  id VARCHAR(64) NOT NULL,
  project_id CHAR(36) NULL,
  name VARCHAR(190) NOT NULL,
  latitude DECIMAL(10,7) NULL,
  longitude DECIMAL(10,7) NULL,
  location_note VARCHAR(255) NULL,
  data_mode ENUM('field','demonstration') NOT NULL DEFAULT 'field',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  description TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_sites_project (project_id),
  KEY idx_sites_location (latitude, longitude),
  CONSTRAINT fk_sites_project FOREIGN KEY (project_id) REFERENCES restoration_projects(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_site_assignments (
  user_id CHAR(36) NOT NULL,
  site_id VARCHAR(64) NOT NULL,
  role_override VARCHAR(32) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, site_id),
  CONSTRAINT fk_assignment_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_assignment_site FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS devices (
  id VARCHAR(64) NOT NULL,
  site_id VARCHAR(64) NULL,
  name VARCHAR(190) NULL,
  firmware_version VARCHAR(32) NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'unknown',
  last_seen_at DATETIME NULL,
  battery_pct TINYINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_devices_site_seen (site_id, last_seen_at),
  CONSTRAINT fk_devices_site FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS device_credentials (
  id CHAR(36) NOT NULL,
  device_id VARCHAR(64) NOT NULL,
  credential_hash CHAR(64) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  expires_at DATETIME NULL,
  rotated_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_device_credentials_hash (credential_hash),
  KEY idx_credentials_device_active (device_id, is_active),
  CONSTRAINT fk_credentials_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sensor_types (
  id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(32) NOT NULL,
  name VARCHAR(100) NOT NULL,
  unit VARCHAR(32) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_sensor_code (code)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sensor_readings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  site_id VARCHAR(64) NOT NULL,
  device_id VARCHAR(64) NULL,
  reading_sequence VARCHAR(64) NULL,
  temperature_c DECIMAL(5,2) NULL,
  water_level_cm DECIMAL(7,2) NULL,
  salinity_index DECIMAL(5,2) NULL,
  flood_min_today INT UNSIGNED NULL,
  battery_pct TINYINT UNSIGNED NULL,
  battery_voltage DECIMAL(4,2) NULL,
  firmware_version VARCHAR(32) NULL,
  origin ENUM('hardware','seed','manual') NOT NULL DEFAULT 'hardware',
  quality_status VARCHAR(32) NOT NULL DEFAULT 'measured',
  recorded_at DATETIME NOT NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_site_sequence (site_id, reading_sequence),
  KEY idx_readings_site_time (site_id, recorded_at),
  KEY idx_readings_device_time (device_id, recorded_at),
  CONSTRAINT fk_readings_site FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
  CONSTRAINT fk_readings_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS device_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_id VARCHAR(64) NOT NULL,
  event_type VARCHAR(32) NOT NULL,
  message VARCHAR(255) NULL,
  severity VARCHAR(16) NOT NULL DEFAULT 'info',
  occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_device_events (device_id, occurred_at),
  CONSTRAINT fk_device_events_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS planting_batches (
  id CHAR(36) NOT NULL,
  site_id VARCHAR(64) NOT NULL,
  species VARCHAR(190) NOT NULL,
  planted_at DATE NOT NULL,
  responsible_user_id CHAR(36) NULL,
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_batch_site_date (site_id, planted_at),
  CONSTRAINT fk_batches_site FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
  CONSTRAINT fk_batches_user FOREIGN KEY (responsible_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS mangrove_species (
  id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(190) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_mangrove_species_name (name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS planting_records (
  id CHAR(36) NOT NULL,
  batch_id CHAR(36) NOT NULL,
  site_id VARCHAR(64) NOT NULL,
  planting_date DATE NOT NULL,
  species VARCHAR(190) NOT NULL,
  species_id SMALLINT UNSIGNED NULL,
  quantity INT UNSIGNED NOT NULL,
  planting_method VARCHAR(190) NULL,
  responsible_user_id CHAR(36) NULL,
  idempotency_key VARCHAR(64) NULL,
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_plantings_site_date (site_id, planting_date),
  KEY idx_plantings_species (species_id),
  UNIQUE KEY uq_plantings_idempotency (idempotency_key),
  CONSTRAINT fk_plantings_batch FOREIGN KEY (batch_id) REFERENCES planting_batches(id) ON DELETE CASCADE,
  CONSTRAINT fk_plantings_site FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
  CONSTRAINT fk_plantings_user FOREIGN KEY (responsible_user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_plantings_species FOREIGN KEY (species_id) REFERENCES mangrove_species(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS seedling_assessments (
  id CHAR(36) NOT NULL,
  site_id VARCHAR(64) NOT NULL,
  batch_id CHAR(36) NULL,
  assessed_at DATETIME NOT NULL,
  checked_count INT UNSIGNED NOT NULL,
  alive_count INT UNSIGNED NOT NULL,
  dead_count INT UNSIGNED NULL,
  height_cm DECIMAL(6,2) NULL,
  notes TEXT NULL,
  assessor_user_id CHAR(36) NULL,
  source VARCHAR(32) NOT NULL DEFAULT 'phone',
  idempotency_key VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_assessments_site_time (site_id, assessed_at),
  KEY idx_assessments_batch (batch_id, assessed_at),
  UNIQUE KEY uq_assessments_idempotency (idempotency_key),
  CONSTRAINT fk_assessments_site FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
  CONSTRAINT fk_assessments_batch FOREIGN KEY (batch_id) REFERENCES planting_batches(id) ON DELETE SET NULL,
  CONSTRAINT fk_assessments_user FOREIGN KEY (assessor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS field_reports (
  id CHAR(36) NOT NULL,
  site_id VARCHAR(64) NOT NULL,
  report_type VARCHAR(32) NOT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'open',
  observations TEXT NULL,
  reported_by CHAR(36) NULL,
  idempotency_key VARCHAR(64) NULL,
  reported_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_reports_site_time (site_id, reported_at),
  UNIQUE KEY uq_reports_idempotency (idempotency_key),
  CONSTRAINT fk_reports_site FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
  CONSTRAINT fk_reports_user FOREIGN KEY (reported_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS alert_thresholds (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  site_id VARCHAR(64) NULL,
  sensor_code VARCHAR(32) NOT NULL,
  low_value DECIMAL(10,2) NULL,
  high_value DECIMAL(10,2) NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  KEY idx_threshold_sensor (sensor_code, site_id),
  CONSTRAINT fk_threshold_site FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS environmental_alerts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  site_id VARCHAR(64) NOT NULL,
  device_id VARCHAR(64) NULL,
  alert_type VARCHAR(32) NOT NULL,
  severity VARCHAR(16) NOT NULL,
  message VARCHAR(255) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'active',
  triggered_at DATETIME NOT NULL,
  resolved_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_alerts_site_status (site_id, status, triggered_at),
  CONSTRAINT fk_alerts_site FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
  CONSTRAINT fk_alerts_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id CHAR(36) NULL,
  action VARCHAR(64) NOT NULL,
  entity_type VARCHAR(64) NULL,
  entity_id VARCHAR(64) NULL,
  ip_address VARCHAR(45) NULL,
  details JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_created (created_at),
  CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sessions (
  token_hash CHAR(64) NOT NULL,
  role_name VARCHAR(32) NOT NULL,
  user_id CHAR(36) NULL,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  PRIMARY KEY (token_hash),
  KEY idx_sessions_expiry (expires_at),
  CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
