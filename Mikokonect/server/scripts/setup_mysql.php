<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/app.php';
require_once dirname(__DIR__) . '/src/Database.php';

function requiredEnvironment(string $key): string
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        throw new RuntimeException("Required environment variable {$key} is missing");
    }
    return $value;
}

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM information_schema.columns
         WHERE table_schema=DATABASE() AND table_name=:table_name AND column_name=:column_name'
    );
    $statement->execute(['table_name' => $table, 'column_name' => $column]);
    return (bool) $statement->fetchColumn();
}

function indexExists(PDO $pdo, string $table, string $index): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM information_schema.statistics
         WHERE table_schema=DATABASE() AND table_name=:table_name AND index_name=:index_name'
    );
    $statement->execute(['table_name' => $table, 'index_name' => $index]);
    return (bool) $statement->fetchColumn();
}

function constraintExists(PDO $pdo, string $constraint): bool
{
    $statement = $pdo->prepare(
        'SELECT 1 FROM information_schema.table_constraints
         WHERE table_schema=DATABASE() AND constraint_name=:constraint_name'
    );
    $statement->execute(['constraint_name' => $constraint]);
    return (bool) $statement->fetchColumn();
}

try {
    if (!extension_loaded('pdo_mysql')) {
        throw new RuntimeException('The PHP pdo_mysql extension is required');
    }

    $database = requiredEnvironment('DB_NAME');
    if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $database)) {
        throw new RuntimeException('DB_NAME contains unsupported characters');
    }

    $pdo = \Mikokonect\Database::connection();
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS schema_migrations (
            version VARCHAR(190) NOT NULL PRIMARY KEY,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $migrationDirectory = dirname(__DIR__, 2) . '/database/migrations';
    $files = glob($migrationDirectory . '/*.sql') ?: [];
    sort($files, SORT_STRING);
    foreach ($files as $file) {
        $version = basename($file);
        $check = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE version=:version');
        $check->execute(['version' => $version]);
        if ($check->fetchColumn()) {
            continue;
        }

        if ($version === '001_create_mikokonect_schema.sql') {
            $sql = (string) file_get_contents($file);
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $pdo->exec($statement);
            }
        } elseif ($version === '002_add_reading_firmware_metadata.sql') {
            if (!columnExists($pdo, 'sensor_readings', 'firmware_version')) {
                $pdo->exec('ALTER TABLE sensor_readings ADD COLUMN firmware_version VARCHAR(32) NULL AFTER battery_voltage');
            }
            if (!indexExists($pdo, 'sensor_readings', 'idx_readings_received')) {
                $pdo->exec('ALTER TABLE sensor_readings ADD INDEX idx_readings_received (received_at)');
            }
        } elseif ($version === '003_mangrove_species_and_offline_keys.sql') {
            $sql = (string) file_get_contents($file);
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                $pdo->exec($statement);
            }
            $dataModeWasMissing = !columnExists($pdo, 'restoration_sites', 'data_mode');
            foreach ([
                ['restoration_sites', 'is_active', 'TINYINT(1) NOT NULL DEFAULT 1'],
                ['restoration_sites', 'data_mode', "ENUM('field','demonstration') NOT NULL DEFAULT 'field'"],
                ['planting_records', 'species_id', 'SMALLINT UNSIGNED NULL AFTER species'],
                ['planting_records', 'idempotency_key', 'VARCHAR(64) NULL'],
                ['seedling_assessments', 'idempotency_key', 'VARCHAR(64) NULL'],
                ['field_reports', 'idempotency_key', 'VARCHAR(64) NULL'],
            ] as [$table, $column, $definition]) {
                if (!columnExists($pdo, $table, $column)) {
                    $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
                }
            }
            if ($dataModeWasMissing && columnExists($pdo, 'restoration_sites', 'is_demo')) {
                $pdo->exec("UPDATE restoration_sites SET data_mode=IF(is_demo=1,'demonstration','field')");
            }
            if (columnExists($pdo, 'devices', 'credential_hash')) {
                $pdo->exec(
                    'INSERT IGNORE INTO device_credentials (id,device_id,credential_hash,is_active,created_at)
                     SELECT UUID(),d.id,d.credential_hash,1,UTC_TIMESTAMP()
                     FROM devices d
                     WHERE d.credential_hash IS NOT NULL AND d.credential_hash<>""
                       AND NOT EXISTS (
                         SELECT 1 FROM device_credentials c
                         WHERE c.device_id=d.id AND c.credential_hash=d.credential_hash
                       )'
                );
            }
            foreach ([
                ['planting_records', 'uq_plantings_idempotency', 'UNIQUE KEY `uq_plantings_idempotency` (`idempotency_key`)'],
                ['planting_records', 'idx_plantings_species', 'KEY `idx_plantings_species` (`species_id`)'],
                ['seedling_assessments', 'uq_assessments_idempotency', 'UNIQUE KEY `uq_assessments_idempotency` (`idempotency_key`)'],
                ['field_reports', 'uq_reports_idempotency', 'UNIQUE KEY `uq_reports_idempotency` (`idempotency_key`)'],
            ] as [$table, $index, $definition]) {
                if ($table === 'field_reports' && indexExists($pdo, $table, 'uq_field_reports_idempotency')) {
                    continue;
                }
                if (!indexExists($pdo, $table, $index)) {
                    $pdo->exec("ALTER TABLE `{$table}` ADD {$definition}");
                }
            }
            if (!constraintExists($pdo, 'fk_plantings_species')) {
                $pdo->exec(
                    'ALTER TABLE planting_records ADD CONSTRAINT fk_plantings_species
                     FOREIGN KEY (species_id) REFERENCES mangrove_species(id) ON DELETE SET NULL'
                );
            }
        } elseif ($version === '004_reading_origin.sql') {
            if (!columnExists($pdo, 'sensor_readings', 'origin')) {
                $pdo->exec(
                    "ALTER TABLE sensor_readings ADD COLUMN origin ENUM('hardware','seed','manual') NOT NULL DEFAULT 'hardware' AFTER firmware_version"
                );
            }
        } elseif ($version === '005_alert_reading_relation.sql') {
            if (!columnExists($pdo, 'environmental_alerts', 'sensor_reading_id')) {
                $pdo->exec('ALTER TABLE environmental_alerts ADD COLUMN sensor_reading_id BIGINT UNSIGNED NULL AFTER device_id');
            }
            if (!indexExists($pdo, 'environmental_alerts', 'idx_alerts_reading')) {
                $pdo->exec('ALTER TABLE environmental_alerts ADD INDEX idx_alerts_reading (sensor_reading_id)');
            }
            if (!constraintExists($pdo, 'fk_alerts_reading')) {
                $pdo->exec(
                    'ALTER TABLE environmental_alerts ADD CONSTRAINT fk_alerts_reading
                     FOREIGN KEY (sensor_reading_id) REFERENCES sensor_readings(id) ON DELETE SET NULL'
                );
            }
        }

        $mark = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (:version)');
        $mark->execute(['version' => $version]);
        echo "Applied {$version}\n";
    }

    $seedFile = dirname(__DIR__, 2) . '/database/seeds/001_seed_roles_and_sensors.sql';
    $seedSql = (string) file_get_contents($seedFile);
    foreach (array_filter(array_map('trim', explode(';', $seedSql))) as $statement) {
        $pdo->exec($statement);
    }
    echo "MySQL schema ready.\n";
} catch (Throwable $exception) {
    error_log('Mikokonect MySQL setup failed: ' . $exception->getMessage());
    fwrite(STDERR, "MySQL setup failed. Check environment variables, permissions and server logs.\n");
    exit(1);
}
