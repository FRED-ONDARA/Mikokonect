-- MIKOKONECT demonstration seed data
-- All sites, readings and restoration records below are explicitly marked as demonstration data.
-- They are suitable for hackathon display, not scientific measurement or carbon-credit reporting.

INSERT IGNORE INTO roles (id, name, description) VALUES
    (1, 'guide', 'Partner or community guide with read-only access'),
    (2, 'volunteer', 'Community planter and field-data submitter'),
    (3, 'lead', 'Restoration administrator with management access');

INSERT IGNORE INTO permissions (id, name, description) VALUES
    (1, 'sites.read', 'View restoration sites'),
    (2, 'readings.read', 'View environmental readings'),
    (3, 'plantings.create', 'Create planting records'),
    (4, 'assessments.create', 'Create seedling assessments'),
    (5, 'sites.manage', 'Create and update restoration sites'),
    (6, 'records.delete', 'Delete restoration records'),
    (7, 'devices.manage', 'Register and rotate devices'),
    (8, 'reports.read', 'View and export reports');

INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES
    (1, 1), (1, 2), (1, 8),
    (2, 1), (2, 2), (2, 3), (2, 4), (2, 8),
    (3, 1), (3, 2), (3, 3), (3, 4), (3, 5),
    (3, 6), (3, 7), (3, 8);

INSERT IGNORE INTO restoration_projects (id, name, description, is_active) VALUES
    ('6b5f7a15-4f19-4d85-a2d2-b31b1e3d1001',
     'Coastal Mangrove Restoration Demonstration',
     'Demonstration project containing seeded records for the MIKOKONECT hackathon prototype.',
     1);

INSERT IGNORE INTO restoration_sites
    (id, project_id, name, latitude, longitude, location_note, description, data_mode, is_active)
VALUES
    ('SITE-001', '6b5f7a15-4f19-4d85-a2d2-b31b1e3d1001', 'Gazi Bay (demo)',
     -4.4219000, 39.5106000, 'Demonstration coordinates', 'Seeded demonstration restoration site.', 'demonstration', 1),
    ('SITE-002', '6b5f7a15-4f19-4d85-a2d2-b31b1e3d1001', 'Mida Creek (demo)',
     -3.3500000, 39.9700000, 'Demonstration coordinates', 'Seeded demonstration restoration site.', 'demonstration', 1),
    ('SITE-003', '6b5f7a15-4f19-4d85-a2d2-b31b1e3d1001', 'Tudor Creek (demo)',
     -4.0200000, 39.6700000, 'Demonstration coordinates', 'Seeded demonstration restoration site.', 'demonstration', 1),
    ('SITE-004', '6b5f7a15-4f19-4d85-a2d2-b31b1e3d1001', 'Lamu Channel (demo)',
     -2.2700000, 40.9000000, 'Demonstration coordinates', 'Seeded demonstration restoration site.', 'demonstration', 1);

INSERT IGNORE INTO users
    (id, name, email, password_hash, organization, plantation_name, plantation_location, role_id, is_active)
VALUES
    ('c4a8fc3d-6db7-4ec9-b6dd-100000000001', 'Demo Restoration Administrator', NULL, NULL,
     'Demo Organization', 'Gazi Bay Project', 'Gazi Bay', 3, 1),
    ('c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'Demo Field Officer', NULL, NULL,
     'Demo Organization', 'Mida Creek Project', 'Mida Creek', 2, 1),
    ('c4a8fc3d-6db7-4ec9-b6dd-100000000003', 'Demo Community Partner', NULL, NULL,
     'Demo Community', 'Tudor Creek Project', 'Tudor Creek', 1, 1);

INSERT IGNORE INTO devices
    (id, site_id, name, firmware_version, status, last_seen_at, battery_pct)
VALUES
    ('legacy-SITE-001', 'SITE-001', 'Legacy demonstration ESP32', NULL, 'unknown', '2026-12-05 09:24:53', 88),
    ('legacy-SITE-002', 'SITE-002', 'Legacy demonstration ESP32', NULL, 'unknown', '2026-12-05 09:24:53', 75),
    ('legacy-SITE-003', 'SITE-003', 'Legacy demonstration ESP32', NULL, 'unknown', '2026-12-05 09:24:53', 55),
    ('legacy-SITE-004', 'SITE-004', 'Legacy demonstration ESP32', NULL, 'unknown', '2026-12-05 01:24:53', 34);

INSERT IGNORE INTO sensor_types (code, name, unit) VALUES
    ('temperature', 'Water temperature', 'C'),
    ('water_level', 'Water level', 'cm'),
    ('salinity_index', 'Relative salinity index', '0-100'),
    ('battery_voltage', 'Battery voltage', 'V'),
    ('battery_pct', 'Battery percentage', '%'),
    ('flood_duration', 'Flood duration', 'minutes');

INSERT IGNORE INTO sensor_readings
    (site_id, device_id, reading_sequence, temperature_c, water_level_cm, salinity_index,
     flood_min_today, battery_pct, battery_voltage, firmware_version, quality_status, origin,
     recorded_at, received_at)
VALUES
    ('SITE-001', 'legacy-SITE-001', 'demo-SITE-001-001', 30.0, 30.1, 55.0, 420, 88, 3.90, NULL, 'measured', 'seed', '2026-12-05 07:24:53', '2026-12-05 07:25:00'),
    ('SITE-001', 'legacy-SITE-001', 'demo-SITE-001-002', 29.8, 32.4, 54.6, 420, 87, 3.90, NULL, 'measured', 'seed', '2026-12-05 08:24:53', '2026-12-05 08:25:00'),
    ('SITE-001', 'legacy-SITE-001', 'demo-SITE-001-003', 30.0, 28.9, 52.9, 420, 88, 3.90, NULL, 'measured', 'seed', '2026-12-05 09:24:53', '2026-12-05 09:25:00'),
    ('SITE-002', 'legacy-SITE-002', 'demo-SITE-002-001', 31.2, 40.0, 58.0, 480, 76, 3.90, NULL, 'measured', 'seed', '2026-12-05 07:24:53', '2026-12-05 07:25:00'),
    ('SITE-002', 'legacy-SITE-002', 'demo-SITE-002-002', 31.8, 38.2, 59.2, 480, 76, 3.90, NULL, 'measured', 'seed', '2026-12-05 08:24:53', '2026-12-05 08:25:00'),
    ('SITE-002', 'legacy-SITE-002', 'demo-SITE-002-003', 32.2, 39.5, 57.0, 424, 75, 3.90, NULL, 'measured', 'seed', '2026-12-05 09:24:53', '2026-12-05 09:25:00'),
    ('SITE-003', 'legacy-SITE-003', 'demo-SITE-003-001', 35.4, 12.0, 76.0, 432, 56, 3.90, NULL, 'measured', 'seed', '2026-12-05 07:24:53', '2026-12-05 07:25:00'),
    ('SITE-003', 'legacy-SITE-003', 'demo-SITE-003-002', 35.8, 10.4, 79.5, 432, 55, 3.90, NULL, 'measured', 'seed', '2026-12-05 08:24:53', '2026-12-05 08:25:00'),
    ('SITE-003', 'legacy-SITE-003', 'demo-SITE-003-003', 36.4, 8.3, 78.6, 432, 55, 3.90, NULL, 'measured', 'seed', '2026-12-05 09:24:53', '2026-12-05 09:25:00'),
    ('SITE-004', 'legacy-SITE-004', 'demo-SITE-004-001', 29.1, 52.0, 51.0, 524, 36, 3.90, NULL, 'measured', 'seed', '2026-12-04 23:24:53', '2026-12-04 23:25:00'),
    ('SITE-004', 'legacy-SITE-004', 'demo-SITE-004-002', 29.6, 54.2, 53.4, 524, 35, 3.90, NULL, 'measured', 'seed', '2026-12-05 00:24:53', '2026-12-05 00:25:00'),
    ('SITE-004', 'legacy-SITE-004', 'demo-SITE-004-003', 30.9, 51.7, 54.1, 524, 34, 3.90, NULL, 'measured', 'seed', '2026-12-05 01:24:53', '2026-12-05 01:25:00');

INSERT IGNORE INTO planting_batches
    (id, site_id, species, planted_at, responsible_user_id, notes)
VALUES
    ('d7e1aa10-7eb7-4eb9-a2c1-200000000001', 'SITE-001', 'Rhizophora mucronata', '2025-10-31',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'Demonstration planting batch'),
    ('d7e1aa10-7eb7-4eb9-a2c1-200000000002', 'SITE-002', 'Rhizophora mucronata', '2025-10-31',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'Demonstration planting batch'),
    ('d7e1aa10-7eb7-4eb9-a2c1-200000000003', 'SITE-003', 'Rhizophora mucronata', '2025-10-31',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'Demonstration planting batch'),
    ('d7e1aa10-7eb7-4eb9-a2c1-200000000004', 'SITE-004', 'Rhizophora mucronata', '2025-10-31',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'Demonstration planting batch');

INSERT IGNORE INTO planting_records
    (id, batch_id, site_id, planting_date, species, quantity, planting_method, responsible_user_id, notes)
VALUES
    ('9333859b-6aef-4eb9-a2c1-300000000001', 'd7e1aa10-7eb7-4eb9-a2c1-200000000001', 'SITE-001',
     '2025-10-31', 'Rhizophora mucronata', 1200, 'Propagules by hand',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'Demonstration record'),
    ('9333859b-6aef-4eb9-a2c1-300000000002', 'd7e1aa10-7eb7-4eb9-a2c1-200000000002', 'SITE-002',
     '2025-10-31', 'Rhizophora mucronata', 800, 'Propagules by hand',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'Demonstration record'),
    ('9333859b-6aef-4eb9-a2c1-300000000003', 'd7e1aa10-7eb7-4eb9-a2c1-200000000003', 'SITE-003',
     '2025-10-31', 'Rhizophora mucronata', 1000, 'Propagules by hand',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'Demonstration record'),
    ('9333859b-6aef-4eb9-a2c1-300000000004', 'd7e1aa10-7eb7-4eb9-a2c1-200000000004', 'SITE-004',
     '2025-10-31', 'Rhizophora mucronata', 600, 'Propagules by hand',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'Demonstration record');

INSERT IGNORE INTO seedling_assessments
    (id, site_id, batch_id, assessed_at, checked_count, alive_count, dead_count,
     height_cm, notes, assessor_user_id, source)
VALUES
    ('9be1aa10-7eb7-4eb9-a2c1-400000000001', 'SITE-001', 'd7e1aa10-7eb7-4eb9-a2c1-200000000001',
     '2026-11-30 09:24:53', 1200, 1020, 180, 60.00, 'Healthy demonstration assessment',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'phone'),
    ('9be1aa10-7eb7-4eb9-a2c1-400000000002', 'SITE-002', 'd7e1aa10-7eb7-4eb9-a2c1-200000000002',
     '2026-11-30 09:24:53', 800, 610, 190, 58.00, 'Demonstration assessment',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'phone'),
    ('9be1aa10-7eb7-4eb9-a2c1-400000000003', 'SITE-003', 'd7e1aa10-7eb7-4eb9-a2c1-200000000003',
     '2026-11-30 09:24:53', 1000, 380, 620, 45.00,
     'Heat stress, crab damage and silt build-up in demonstration record',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'phone'),
    ('9be1aa10-7eb7-4eb9-a2c1-400000000004', 'SITE-004', 'd7e1aa10-7eb7-4eb9-a2c1-200000000004',
     '2026-11-30 09:24:53', 600, 540, 60, 62.00, 'Demonstration assessment',
     'c4a8fc3d-6db7-4ec9-b6dd-100000000002', 'phone');

INSERT IGNORE INTO alert_thresholds (site_id, sensor_code, low_value, high_value, enabled) VALUES
    (NULL, 'temperature', NULL, 35.00, 1),
    (NULL, 'battery_pct', 20.00, NULL, 1),
    (NULL, 'flood_duration', NULL, 1200.00, 1),
    (NULL, 'salinity_index', NULL, 25.00, 1);
