<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Mikokonect\Database;

function legacyMysqlTimestamp(string $value): string
{
    return (new DateTimeImmutable($value))
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d H:i:s');
}

$pdo = Database::connection();
$file = dirname(__DIR__) . '/data/db.json';
if (!is_file($file)) {
    fwrite(STDERR, "JSON database not found: {$file}\n");
    exit(1);
}
$db = json_decode((string) file_get_contents($file), true);
if (!is_array($db)) {
    fwrite(STDERR, "Invalid JSON database\n");
    exit(1);
}

$pdo->beginTransaction();
try {
    foreach ($db['sites'] ?? [] as $site) {
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO restoration_sites
             (id,name,latitude,longitude,data_mode,is_active,created_at,updated_at)
             VALUES (:id,:name,:lat,:lon,:data_mode,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
        );
        $stmt->execute([
            'id' => (string) $site['id'],
            'name' => (string) $site['name'],
            'lat' => (float) $site['lat'],
            'lon' => (float) $site['lon'],
            'data_mode' => stripos((string) $site['name'], '(demo)') !== false ? 'demonstration' : 'field',
        ]);

        $deviceId = 'legacy-' . $site['id'];
        $pdo->prepare(
            'INSERT IGNORE INTO devices (id,site_id,name,status,created_at)
             VALUES (:id,:site,:name,"unknown",UTC_TIMESTAMP())'
        )->execute(['id' => $deviceId, 'site' => $site['id'], 'name' => 'Legacy device']);
    }

    $readingStmt = $pdo->prepare(
        'INSERT IGNORE INTO sensor_readings
         (site_id,device_id,reading_sequence,temperature_c,water_level_cm,salinity_index,
          flood_min_today,battery_pct,battery_voltage,quality_status,origin,recorded_at,received_at)
         VALUES (:site,:device,:sequence,:temp,:level,:salinity,:flood,:battery_pct,
                 :battery_v,"measured","manual",:recorded,UTC_TIMESTAMP())'
    );
    foreach ($db['readings'] ?? [] as $reading) {
        $readingStmt->execute([
            'site' => (string) $reading['site'],
            'device' => 'legacy-' . $reading['site'],
            'sequence' => hash('sha256', implode('|', [
                $reading['site'], $reading['ts'], $reading['temp_c'] ?? '',
                $reading['level_cm'] ?? '', $reading['salinity_index'] ?? '',
            ])),
            'temp' => $reading['temp_c'] ?? null,
            'level' => $reading['level_cm'] ?? null,
            'salinity' => $reading['salinity_index'] ?? null,
            'flood' => $reading['flood_min_today'] ?? null,
            'battery_pct' => $reading['batt_pct'] ?? null,
            'battery_v' => $reading['batt_v'] ?? null,
            'recorded' => legacyMysqlTimestamp((string) $reading['ts']),
        ]);
    }

    $batchStmt = $pdo->prepare(
        'INSERT IGNORE INTO planting_batches (id,site_id,species,planted_at,notes,created_at)
         VALUES (:id,:site,:species,:date,NULL,UTC_TIMESTAMP())'
    );
    $plantingStmt = $pdo->prepare(
        'INSERT IGNORE INTO planting_records
         (id,batch_id,site_id,planting_date,species,quantity,planting_method,created_at)
         VALUES (:id,:batch,:site,:date,:species,:quantity,:method,UTC_TIMESTAMP())'
    );
    foreach ($db['plantings'] ?? [] as $planting) {
        $id = (string) (($planting['id'] ?? '') ?: sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        ));
        $batchStmt->execute([
            'id' => $id,
            'site' => (string) $planting['site'],
            'species' => (string) ($planting['species'] ?? 'Unknown'),
            'date' => (string) $planting['date'],
        ]);
        $plantingStmt->execute([
            'id' => $id,
            'batch' => $id,
            'site' => (string) $planting['site'],
            'date' => (string) $planting['date'],
            'species' => (string) ($planting['species'] ?? 'Unknown'),
            'quantity' => (int) $planting['number'],
            'method' => (string) ($planting['method'] ?? ''),
        ]);
    }

    $assessmentStmt = $pdo->prepare(
        'INSERT IGNORE INTO seedling_assessments
         (id,site_id,assessed_at,checked_count,alive_count,dead_count,height_cm,notes,source,created_at)
         VALUES (:id,:site,:assessed,:checked,:alive,:dead,:height,:notes,:source,UTC_TIMESTAMP())'
    );
    foreach ($db['visits'] ?? [] as $visit) {
        $checked = (int) ($visit['checked'] ?: ((int) ($visit['alive'] ?? 0) + (int) ($visit['dead'] ?? 0)));
        $assessmentStmt->execute([
            'id' => (string) $visit['id'],
            'site' => (string) $visit['site'],
            'assessed' => legacyMysqlTimestamp((string) $visit['ts']),
            'checked' => $checked,
            'alive' => (int) $visit['alive'],
            'dead' => (int) ($visit['dead'] ?? 0),
            'height' => $visit['height_cm'] ?? null,
            'notes' => (string) ($visit['notes'] ?? ''),
            'source' => (string) ($visit['source'] ?? 'phone'),
        ]);
    }

    $pdo->commit();
    echo "Migration complete\n";
} catch (Throwable $exception) {
    $pdo->rollBack();
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
