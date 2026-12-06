-- MIKOKONECT MySQL schema
-- Target: MySQL 8+ (compatible with XAMPP MariaDB/MySQL for the hackathon)
-- UTF-8, UTC timestamps, InnoDB transactions and referential integrity.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS roles (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(32) NOT NULL,
    description VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS permissions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(64) NOT NULL,
    description VARCHAR(255) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_permissions_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
    role_id SMALLINT UNSIGNED NOT NULL,
    permission_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    CONSTRAINT fk_role_permissions_role
        FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
    CONSTRAINT fk_role_permissions_permission
        FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
    KEY idx_users_role_active (role_id, is_active),
    CONSTRAINT fk_users_role
        FOREIGN KEY (role_id) REFERENCES roles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS restoration_projects (
    id CHAR(36) NOT NULL,
    name VARCHAR(190) NOT NULL,
    description TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_projects_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS restoration_sites (
    id VARCHAR(64) NOT NULL,
    project_id CHAR(36) NULL,
    name VARCHAR(190) NOT NULL,
    latitude DECIMAL(10,7) NULL,
    longitude DECIMAL(10,7) NULL,
    location_note VARCHAR(255) NULL,
    description TEXT NULL,
    data_mode ENUM('field','demonstration') NOT NULL DEFAULT 'field',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_sites_project (project_id),
    KEY idx_sites_location (latitude, longitude),
    KEY idx_sites_active_mode (is_active, data_mode),
    CONSTRAINT fk_sites_project
        FOREIGN KEY (project_id) REFERENCES restoration_projects(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_site_assignments (
    user_id CHAR(36) NOT NULL,
    site_id VARCHAR(64) NOT NULL,
    role_override VARCHAR(32) NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, site_id),
    KEY idx_assignments_site (site_id),
    CONSTRAINT fk_assignments_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_assignments_site
        FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS devices (
    id VARCHAR(64) NOT NULL,
    site_id VARCHAR(64) NULL,
    name VARCHAR(190) NULL,
    firmware_version VARCHAR(32) NULL,
    status ENUM('unknown','provisioned','online','offline','disabled') NOT NULL DEFAULT 'unknown',
    last_seen_at DATETIME NULL,
    battery_pct TINYINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_devices_site_seen (site_id, last_seen_at),
    KEY idx_devices_status_seen (status, last_seen_at),
    CONSTRAINT fk_devices_site
        FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
    CONSTRAINT fk_credentials_device
        FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sensor_types (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(32) NOT NULL,
    name VARCHAR(100) NOT NULL,
    unit VARCHAR(32) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sensor_types_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
    quality_status ENUM('measured','estimated','invalid','missing') NOT NULL DEFAULT 'measured',
    origin ENUM('hardware','seed','manual') NOT NULL DEFAULT 'hardware',
    recorded_at DATETIME NOT NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_readings_site_sequence (site_id, reading_sequence),
    KEY idx_readings_site_time (site_id, recorded_at),
    KEY idx_readings_device_time (device_id, recorded_at),
    KEY idx_readings_received (received_at),
    CONSTRAINT fk_readings_site
        FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
    CONSTRAINT fk_readings_device
        FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    device_id VARCHAR(64) NOT NULL,
    event_type VARCHAR(32) NOT NULL,
    message VARCHAR(255) NULL,
    severity ENUM('info','warning','critical') NOT NULL DEFAULT 'info',
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_device_events_device_time (device_id, occurred_at),
    CONSTRAINT fk_device_events_device
        FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS planting_batches (
    id CHAR(36) NOT NULL,
    site_id VARCHAR(64) NOT NULL,
    species VARCHAR(190) NOT NULL,
    planted_at DATE NOT NULL,
    responsible_user_id CHAR(36) NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_batches_site_date (site_id, planted_at),
    CONSTRAINT fk_batches_site
        FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
    CONSTRAINT fk_batches_responsible_user
        FOREIGN KEY (responsible_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mangrove_species (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(190) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_mangrove_species_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
    KEY idx_plantings_batch (batch_id),
    KEY idx_plantings_species (species_id),
    UNIQUE KEY uq_plantings_idempotency (idempotency_key),
    CONSTRAINT fk_plantings_batch
        FOREIGN KEY (batch_id) REFERENCES planting_batches(id) ON DELETE CASCADE,
    CONSTRAINT fk_plantings_site
        FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
    CONSTRAINT fk_plantings_responsible_user
        FOREIGN KEY (responsible_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_plantings_species
        FOREIGN KEY (species_id) REFERENCES mangrove_species(id) ON DELETE SET NULL,
    CONSTRAINT ck_plantings_quantity_positive CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
    source ENUM('phone','device','manual') NOT NULL DEFAULT 'phone',
    idempotency_key VARCHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_assessments_site_time (site_id, assessed_at),
    KEY idx_assessments_batch_time (batch_id, assessed_at),
    UNIQUE KEY uq_assessments_idempotency (idempotency_key),
    CONSTRAINT fk_assessments_site
        FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
    CONSTRAINT fk_assessments_batch
        FOREIGN KEY (batch_id) REFERENCES planting_batches(id) ON DELETE SET NULL,
    CONSTRAINT fk_assessments_assessor
        FOREIGN KEY (assessor_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT ck_assessments_alive_limit CHECK (alive_count <= checked_count),
    CONSTRAINT ck_assessments_dead_limit CHECK (dead_count IS NULL OR dead_count <= checked_count)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS field_reports (
    id CHAR(36) NOT NULL,
    site_id VARCHAR(64) NOT NULL,
    report_type ENUM('observation','mortality','flooding','environment','challenge','other') NOT NULL,
    status ENUM('open','reviewed','resolved') NOT NULL DEFAULT 'open',
    observations TEXT NULL,
    reported_by CHAR(36) NULL,
    idempotency_key VARCHAR(64) NULL,
    reported_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_field_reports_site_time (site_id, reported_at),
    KEY idx_field_reports_status (status, reported_at),
    UNIQUE KEY uq_field_reports_idempotency (idempotency_key),
    CONSTRAINT fk_field_reports_site
        FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
    CONSTRAINT fk_field_reports_user
        FOREIGN KEY (reported_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alert_thresholds (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    site_id VARCHAR(64) NULL,
    sensor_code VARCHAR(32) NOT NULL,
    low_value DECIMAL(10,2) NULL,
    high_value DECIMAL(10,2) NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_thresholds_sensor_site (sensor_code, site_id),
    CONSTRAINT fk_thresholds_site
        FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS environmental_alerts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    site_id VARCHAR(64) NOT NULL,
    device_id VARCHAR(64) NULL,
    sensor_reading_id BIGINT UNSIGNED NULL,
    alert_type VARCHAR(32) NOT NULL,
    severity ENUM('info','warning','critical') NOT NULL,
    message VARCHAR(255) NOT NULL,
    status ENUM('active','acknowledged','resolved') NOT NULL DEFAULT 'active',
    triggered_at DATETIME NOT NULL,
    resolved_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_alerts_site_status_time (site_id, status, triggered_at),
    KEY idx_alerts_device_time (device_id, triggered_at),
    CONSTRAINT fk_alerts_site
        FOREIGN KEY (site_id) REFERENCES restoration_sites(id) ON DELETE CASCADE,
    CONSTRAINT fk_alerts_device
        FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE SET NULL,
    CONSTRAINT fk_alerts_reading
        FOREIGN KEY (sensor_reading_id) REFERENCES sensor_readings(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
    KEY idx_audit_entity (entity_type, entity_id),
    CONSTRAINT fk_audit_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sessions (
    token_hash CHAR(64) NOT NULL,
    user_id CHAR(36) NULL,
    role_name VARCHAR(32) NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (token_hash),
    KEY idx_sessions_user_expiry (user_id, expires_at),
    KEY idx_sessions_expiry (expires_at),
    CONSTRAINT fk_sessions_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
