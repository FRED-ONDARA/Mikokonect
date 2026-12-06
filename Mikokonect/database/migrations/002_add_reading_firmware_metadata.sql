ALTER TABLE sensor_readings
  ADD COLUMN IF NOT EXISTS firmware_version VARCHAR(32) NULL AFTER battery_voltage,
  ADD INDEX IF NOT EXISTS idx_readings_received (received_at);
