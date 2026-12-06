ALTER TABLE environmental_alerts
  ADD COLUMN sensor_reading_id BIGINT UNSIGNED NULL AFTER device_id,
  ADD KEY idx_alerts_reading (sensor_reading_id),
  ADD CONSTRAINT fk_alerts_reading
    FOREIGN KEY (sensor_reading_id) REFERENCES sensor_readings(id) ON DELETE SET NULL;
