INSERT IGNORE INTO roles (name, description) VALUES
  ('guide', 'View-only partner or guide'),
  ('volunteer', 'Community planter and field submitter'),
  ('lead', 'Restoration administrator');

INSERT IGNORE INTO sensor_types (code, name, unit) VALUES
  ('temperature', 'Water temperature', 'C'),
  ('water_level', 'Water level', 'cm'),
  ('salinity_index', 'Relative salinity index', '0-100'),
  ('battery_voltage', 'Battery voltage', 'V'),
  ('battery_pct', 'Battery percentage', '%'),
  ('flood_duration', 'Flood duration', 'minutes');
