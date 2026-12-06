<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Mikokonect\Database;

$environment = strtolower((string) (getenv('APP_ENV') ?: 'development'));
if ($environment === 'production') {
    fwrite(STDERR, "Demonstration records cannot be seeded in production.\n");
    exit(1);
}

$sites = [
    ['SITE-001', 'Gazi Bay (demo)', -4.4219, 39.5106, 1200, 1020, 30.0, [30.1, 32.4, 28.9]],
    ['SITE-002', 'Mida Creek (demo)', -3.35, 39.97, 800, 610, 31.0, [40.0, 38.2, 39.5]],
    ['SITE-003', 'Tudor Creek (demo)', -4.02, 39.67, 1000, 380, 36.0, [12.0, 10.4, 8.3]],
    ['SITE-004', 'Lamu Channel (demo)', -2.27, 40.9, 600, 540, 29.0, [52.0, 54.2, 51.7]],
];
$projectId = '6b5f7a15-4f19-4d85-a2d2-b31b1e3d1001';
$plantedAt = gmdate('Y-m-d', time() - 400 * 86400);
$assessedAt = gmdate('Y-m-d H:i:s', time() - 5 * 86400);
$now = time();
$pdo = Database::connection();
$pdo->beginTransaction();

try {
    $pdo->prepare(
        'INSERT IGNORE INTO restoration_projects (id,name,description,is_active,created_at)
         VALUES (:id,:name,:description,1,UTC_TIMESTAMP())'
    )->execute([
        'id' => $projectId,
        'name' => 'Coastal Mangrove Restoration Demonstration',
        'description' => 'Controlled sample records for dashboard demonstration; not field measurements.',
    ]);

    $findSite = $pdo->prepare('SELECT data_mode FROM restoration_sites WHERE id=:id');
    $insertSite = $pdo->prepare(
        'INSERT IGNORE INTO restoration_sites
         (id,project_id,name,latitude,longitude,description,data_mode,is_active,created_at,updated_at)
         VALUES (:id,:project,:name,:lat,:lon,:description,"demonstration",1,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
    );
    $insertDevice = $pdo->prepare(
        'INSERT IGNORE INTO devices (id,site_id,name,status,created_at,updated_at)
         VALUES (:id,:site,:name,"unknown",UTC_TIMESTAMP(),UTC_TIMESTAMP())'
    );
    $insertReading = $pdo->prepare(
        'INSERT IGNORE INTO sensor_readings
         (site_id,device_id,reading_sequence,temperature_c,water_level_cm,salinity_index,
          flood_min_today,battery_pct,battery_voltage,quality_status,origin,recorded_at,received_at)
         VALUES (:site,:device,:sequence,:temperature,:level,:salinity,480,:battery,3.90,
                 "estimated","seed",:recorded,UTC_TIMESTAMP())'
    );
    $insertBatch = $pdo->prepare(
        'INSERT IGNORE INTO planting_batches (id,site_id,species,planted_at,notes,created_at)
         VALUES (:id,:site,:species,:date,:notes,UTC_TIMESTAMP())'
    );
    $insertPlanting = $pdo->prepare(
        'INSERT IGNORE INTO planting_records
         (id,batch_id,site_id,planting_date,species,quantity,planting_method,notes,created_at)
         VALUES (:id,:batch,:site,:date,:species,:quantity,:method,:notes,UTC_TIMESTAMP())'
    );
    $insertAssessment = $pdo->prepare(
        'INSERT IGNORE INTO seedling_assessments
         (id,site_id,batch_id,assessed_at,checked_count,alive_count,dead_count,height_cm,
          notes,source,created_at)
         VALUES (:id,:site,:batch,:assessed,:checked,:alive,:dead,60,:notes,"phone",UTC_TIMESTAMP())'
    );

    $addedSites = 0;
    $addedReadings = 0;
    $skippedSites = [];
    foreach ($sites as $index => $site) {
        [$siteId, $name, $lat, $lon, $planted, $alive, $temperature, $levels] = $site;
        $findSite->execute(['id' => $siteId]);
        $existingDemo = $findSite->fetchColumn();
        if ($existingDemo === false) {
            $insertSite->execute([
                'id' => $siteId,
                'project' => $projectId,
                'name' => $name,
                'lat' => $lat,
                'lon' => $lon,
                'description' => 'Simulated demonstration site; readings are not live field measurements.',
            ]);
            $addedSites += $insertSite->rowCount();
            $existingDemo = 'demonstration';
        }
        if ($existingDemo !== 'demonstration') {
            $skippedSites[] = $siteId;
            continue;
        }

        $deviceId = 'demo-' . $siteId;
        $insertDevice->execute([
            'id' => $deviceId,
            'site' => $siteId,
            'name' => 'Simulated demonstration device',
        ]);
        for ($readingIndex = 0; $readingIndex < 3; $readingIndex++) {
            $recorded = gmdate('Y-m-d H:i:s', $now - (($siteId === 'SITE-004' ? 8 : 2) - $readingIndex) * 3600);
            $insertReading->execute([
                'site' => $siteId,
                'device' => $deviceId,
                'sequence' => 'demo-' . $siteId . '-' . ($readingIndex + 1),
                'temperature' => round($temperature + ($readingIndex - 1) * 0.4, 1),
                'level' => $levels[$readingIndex],
                'salinity' => 50 + $index * 7 + $readingIndex,
                'battery' => max(35, 88 - $index * 12 - $readingIndex),
                'recorded' => $recorded,
            ]);
            $addedReadings += $insertReading->rowCount();
        }

        $batchId = 'd7e1aa10-7eb7-4eb9-a2c1-20000000000' . ($index + 1);
        $recordId = '9333859b-6aef-4eb9-a2c1-30000000000' . ($index + 1);
        $assessmentId = '9be1aa10-7eb7-4eb9-a2c1-40000000000' . ($index + 1);
        $insertBatch->execute([
            'id' => $batchId,
            'site' => $siteId,
            'species' => 'Rhizophora mucronata',
            'date' => $plantedAt,
            'notes' => 'Demonstration planting batch.',
        ]);
        $insertPlanting->execute([
            'id' => $recordId,
            'batch' => $batchId,
            'site' => $siteId,
            'date' => $plantedAt,
            'species' => 'Rhizophora mucronata',
            'quantity' => $planted,
            'method' => 'Propagules by hand',
            'notes' => 'Simulated demonstration record.',
        ]);
        $insertAssessment->execute([
            'id' => $assessmentId,
            'site' => $siteId,
            'batch' => $batchId,
            'assessed' => $assessedAt,
            'checked' => $planted,
            'alive' => $alive,
            'dead' => $planted - $alive,
            'notes' => 'Simulated demonstration assessment; not a verified field check.',
        ]);
    }

    $pdo->commit();
    echo "Demo seed complete. Added {$addedSites} sites and {$addedReadings} readings.\n";
    if ($skippedSites) {
        echo 'Skipped existing non-demo site IDs without changing their records: '
            . implode(', ', $skippedSites) . "\n";
    }
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Demo seed failed: " . $exception->getMessage() . "\n");
    exit(1);
}
