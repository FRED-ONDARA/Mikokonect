<?php

declare(strict_types=1);

namespace Mikokonect;

use PDO;
use RuntimeException;

final class Api
{
    public static function dispatch(string $method, string $path): never
    {
        try {
            if ($path === '/health' && $method === 'GET') {
                $pdo = Database::connection();
                $pdo->query('SELECT 1');
                Response::json([
                    'ok' => true,
                    'database' => 'connected',
                    'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
            }
            if ($path === '/login' && $method === 'POST') {
                Response::json(['ok' => true, ...Auth::login()]);
            }
            if ($path === '/logout' && $method === 'POST') {
                Auth::requireRole('guide');
                $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
                if (preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
                    Database::connection()->prepare(
                        'UPDATE sessions SET revoked_at=UTC_TIMESTAMP() WHERE token_hash=:hash'
                    )->execute(['hash' => hash('sha256', trim($matches[1]))]);
                }
                Response::json(['ok' => true]);
            }
            if ($path === '/signup' && $method === 'POST') {
                self::signup();
            }
            if ($path === '/readings' && $method === 'POST') {
                if (!Auth::deviceRole()) {
                    throw new RuntimeException('Bad device key', 401);
                }
                self::createReading();
            }
            if ($path === '/visits' && $method === 'POST') {
                if (!Auth::deviceRole()) {
                    Auth::requireRole('volunteer');
                    $source = 'phone';
                } else {
                    $source = 'device';
                }
                self::createVisit($source);
            }
            if ($path === '/plantings' && $method === 'POST') {
                Auth::requireRole('volunteer');
                self::createPlanting();
            }
            if ($path === '/sites' && $method === 'GET') {
                Auth::requireRole('guide');
                self::listSites();
            }
            if ($path === '/sites' && $method === 'POST') {
                Auth::requireRole('lead');
                self::upsertSite();
            }
            if (preg_match('#^/sites/([^/]+)/readings$#', $path, $matches) && $method === 'GET') {
                Auth::requireRole('guide');
                self::siteReadings(rawurldecode($matches[1]));
            }
            if (preg_match('#^/sites/([^/]+)/records$#', $path, $matches) && $method === 'GET') {
                Auth::requireRole('guide');
                self::siteRecords(rawurldecode($matches[1]));
            }
            if ($path === '/alerts' && $method === 'GET') {
                Auth::requireRole('guide');
                self::alerts();
            }
            if ($path === '/devices' && $method === 'GET') {
                Auth::requireRole('guide');
                self::devices();
            }
            if ($path === '/devices' && $method === 'POST') {
                Auth::requireRole('lead');
                self::provisionDevice();
            }
            if (preg_match('#^/devices/([^/]+)/rotate$#', $path, $matches) && $method === 'POST') {
                Auth::requireRole('lead');
                self::rotateDeviceCredential(rawurldecode($matches[1]));
            }
            if ($path === '/report.csv' && $method === 'GET') {
                Auth::requireRole('guide');
                self::csv();
            }
            if (preg_match('#^/records/(plantings|visits)/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
                Auth::requireRole('lead');
                self::deleteRecord($matches[1], rawurldecode($matches[2]));
            }

            Response::error('Endpoint not found', 404);
        } catch (RuntimeException $exception) {
            Response::error($exception->getMessage(), (int) ($exception->getCode() ?: 400));
        } catch (\Throwable $exception) {
            error_log($exception->getMessage());
            Response::error('Internal server error', 500);
        }
    }

    private static function signup(): never
    {
        $b = Request::body();
        $name = trim((string) ($b['name'] ?? ''));
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        $organization = trim((string) ($b['organization'] ?? ''));
        $plantationName = trim((string) ($b['plantationName'] ?? ''));
        $plantationLocation = trim((string) ($b['plantationLocation'] ?? ''));
        $requestedRole = (string) ($b['role'] ?? '');
        if (!in_array($requestedRole, ['volunteer', 'lead', 'guide'], true)
            || $name === '' || $organization === '' || $plantationName === '' || $plantationLocation === '') {
            throw new RuntimeException('Name, organization, plantation name, plantation location and role are required', 400);
        }

        $pdo = Database::connection();
        $roleStmt = $pdo->prepare('SELECT id FROM roles WHERE name=:name');
        $roleStmt->execute(['name' => $requestedRole]);
        $roleId = $roleStmt->fetchColumn();
        if (!$roleId) {
            throw new RuntimeException('Invalid role', 400);
        }

        $id = self::uuid();
        $passwordHash = isset($b['password']) && (string) $b['password'] !== ''
            ? password_hash((string) $b['password'], PASSWORD_DEFAULT)
            : null;
        $stmt = $pdo->prepare(
            'INSERT INTO users (id,name,email,password_hash,organization,plantation_name,plantation_location,role_id,is_active,created_at,updated_at)
             VALUES (:id,:name,NULLIF(:email,""),:password,:organization,:plantation_name,:plantation_location,:role,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE name=VALUES(name),password_hash=COALESCE(VALUES(password_hash),password_hash),
             organization=VALUES(organization),plantation_name=VALUES(plantation_name),
             plantation_location=VALUES(plantation_location),role_id=VALUES(role_id),updated_at=UTC_TIMESTAMP()'
        );
        $stmt->execute([
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'password' => $passwordHash,
            'organization' => $organization,
            'plantation_name' => $plantationName,
            'plantation_location' => $plantationLocation,
            'role' => $roleId,
        ]);

        $pins = [
            'volunteer' => $_ENV['VOLUNTEER_PIN'] ?? '1111',
            'lead' => $_ENV['LEAD_PIN'] ?? '2222',
            'guide' => $_ENV['GUIDE_PIN'] ?? '3333',
        ];
        Response::json([
            'ok' => true,
            'pinSent' => true,
            'demoPin' => $pins[$requestedRole],
            'role' => $requestedRole,
            'name' => $name,
            'organization' => $organization,
            'plantationName' => $plantationName,
            'plantationLocation' => $plantationLocation,
            'message' => "Registration complete. Your {$requestedRole} PIN is available for demo login.",
        ]);
    }

    private static function createReading(): never
    {
        $b = Request::body();
        if (!isset($b['site'], $b['ts'])) {
            throw new RuntimeException('site and ts required', 400);
        }
        $pdo = Database::connection();
        $siteStmt = $pdo->prepare('SELECT id FROM restoration_sites WHERE id=:id');
        $siteStmt->execute(['id' => (string) $b['site']]);
        if (!$siteStmt->fetchColumn()) {
            throw new RuntimeException('Unknown site. Create it first.', 404);
        }

        $values = self::readingValues($b);
        $sequence = isset($b['sequence']) && $b['sequence'] !== ''
            ? (string) $b['sequence']
            : hash('sha256', implode('|', [(string) $b['site'], (string) $b['ts'], json_encode($values)]));
        $deviceId = isset($b['device_id']) ? (string) $b['device_id'] : null;
        if ($deviceId !== null) {
            $deviceStmt = $pdo->prepare(
                'SELECT id FROM devices WHERE id=:id AND (site_id=:site OR site_id IS NULL)'
            );
            $deviceStmt->execute(['id' => $deviceId, 'site' => (string) $b['site']]);
            if (!$deviceStmt->fetchColumn()) {
                throw new RuntimeException('Device is unknown or assigned to another site', 403);
            }
        }
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO sensor_readings
             (site_id,device_id,reading_sequence,temperature_c,water_level_cm,salinity_index,
              flood_min_today,battery_pct,battery_voltage,firmware_version,quality_status,recorded_at,received_at)
             VALUES (:site,:device,:sequence,:temperature,:level,:salinity,:flood,:battery_pct,:battery_v,:firmware,"measured",:recorded,UTC_TIMESTAMP())'
        );
        $stmt->execute([
            'site' => (string) $b['site'],
            'device' => $deviceId,
            'sequence' => $sequence,
            'temperature' => $values['temperature'],
            'level' => $values['level'],
            'salinity' => $values['salinity'],
            'flood' => $values['flood'],
            'battery_pct' => $values['battery_pct'],
            'battery_v' => $values['battery_v'],
            'firmware' => isset($b['firmware_version']) ? substr((string) $b['firmware_version'], 0, 32) : null,
            'recorded' => self::mysqlTimestamp((string) $b['ts']),
        ]);
        $duplicate = $stmt->rowCount() === 0;

        $firmware = isset($b['firmware_version']) ? substr((string) $b['firmware_version'], 0, 32) : null;
        if ($deviceId !== null) {
            $pdo->prepare(
                'UPDATE devices SET last_seen_at=UTC_TIMESTAMP(),battery_pct=:battery,status="online",
                 firmware_version=COALESCE(:firmware,firmware_version)
                 WHERE id=:device'
            )->execute([
                'battery' => $values['battery_pct'],
                'firmware' => $firmware,
                'device' => $deviceId,
            ]);
        } else {
            $pdo->prepare(
                'UPDATE devices SET last_seen_at=UTC_TIMESTAMP(),battery_pct=:battery,status="online",
                 firmware_version=COALESCE(:firmware,firmware_version)
                 WHERE site_id=:site'
            )->execute([
                'battery' => $values['battery_pct'],
                'firmware' => $firmware,
                'site' => (string) $b['site'],
            ]);
        }

        Response::json(['ok' => true, 'duplicate' => $duplicate]);
    }

    private static function createVisit(string $source): never
    {
        $b = Request::body();
        if (!isset($b['site'], $b['alive'])) {
            throw new RuntimeException('site and alive required', 400);
        }
        $checked = (int) ($b['checked'] ?? 0);
        $alive = (int) $b['alive'];
        $dead = (int) ($b['dead'] ?? 0);
        if ($checked < 0 || $alive < 0 || $dead < 0 || $alive > $checked) {
            throw new RuntimeException('Invalid assessment counts', 400);
        }
        $pdo = Database::connection();
        $id = (string) ($b['id'] ?? self::uuid());
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO seedling_assessments
             (id,site_id,assessed_at,checked_count,alive_count,dead_count,height_cm,notes,source,created_at)
             VALUES (:id,:site,:assessed,:checked,:alive,:dead,:height,:notes,:source,UTC_TIMESTAMP())'
        );
        $stmt->execute([
            'id' => $id,
            'site' => (string) $b['site'],
            'assessed' => isset($b['ts']) ? self::mysqlTimestamp((string) $b['ts']) : gmdate('Y-m-d H:i:s'),
            'checked' => $checked,
            'alive' => $alive,
            'dead' => $dead,
            'height' => isset($b['height_cm']) ? (float) $b['height_cm'] : null,
            'notes' => (string) ($b['notes'] ?? ''),
            'source' => $source,
        ]);
        Response::json(['ok' => true, 'duplicate' => $stmt->rowCount() === 0]);
    }

    private static function createPlanting(): never
    {
        $b = Request::body();
        if (!isset($b['site'], $b['number']) || (int) $b['number'] <= 0) {
            throw new RuntimeException('site and number required', 400);
        }
        $pdo = Database::connection();
        $date = (string) ($b['date'] ?? gmdate('Y-m-d'));
        $species = (string) ($b['species'] ?? 'unknown');
        $method = (string) ($b['method'] ?? '');
        $batchId = self::uuid();
        $pdo->prepare(
            'INSERT INTO planting_batches (id,site_id,species,planted_at,notes,created_at)
             VALUES (:id,:site,:species,:date,NULL,UTC_TIMESTAMP())'
        )->execute(['id' => $batchId, 'site' => (string) $b['site'], 'species' => $species, 'date' => $date]);
        $id = self::uuid();
        $pdo->prepare(
            'INSERT INTO planting_records
             (id,batch_id,site_id,planting_date,species,quantity,planting_method,created_at)
             VALUES (:id,:batch,:site,:date,:species,:quantity,:method,UTC_TIMESTAMP())'
        )->execute([
            'id' => $id,
            'batch' => $batchId,
            'site' => (string) $b['site'],
            'date' => $date,
            'species' => $species,
            'quantity' => (int) $b['number'],
            'method' => $method,
        ]);
        Response::json(['ok' => true, 'id' => $id]);
    }

    private static function upsertSite(): never
    {
        $b = Request::body();
        if (!isset($b['id'], $b['name'])) {
            throw new RuntimeException('id and name required', 400);
        }
        $id = trim((string) $b['id']);
        $lat = (float) ($b['lat'] ?? 0);
        $lon = (float) ($b['lon'] ?? 0);
        Database::connection()->prepare(
            'INSERT INTO restoration_sites (id,name,latitude,longitude,is_demo,created_at,updated_at)
             VALUES (:id,:name,:lat,:lon,:demo,UTC_TIMESTAMP(),UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE name=VALUES(name),latitude=VALUES(latitude),
             longitude=VALUES(longitude),updated_at=UTC_TIMESTAMP()'
        )->execute([
            'id' => $id,
            'name' => trim((string) $b['name']),
            'lat' => $lat,
            'lon' => $lon,
            'demo' => stripos((string) $b['name'], '(demo)') !== false ? 1 : 0,
        ]);
        Response::json(['ok' => true]);
    }

    private static function listSites(): never
    {
        $pdo = Database::connection();
        $role = Auth::requireRole('guide')['role'];
        $sites = $pdo->query('SELECT id,name,latitude AS lat,longitude AS lon,is_demo FROM restoration_sites ORDER BY name')->fetchAll();
        $output = [];
        foreach ($sites as $site) {
            $output[] = self::publicSite($site, $role);
        }
        Response::json($output);
    }

    private static function publicSite(array $site, string $role): array
    {
        $pdo = Database::connection();
        $id = (string) $site['id'];
        $latest = $pdo->prepare(
            'SELECT temperature_c AS temp_c,water_level_cm AS level_cm,salinity_index,
                    flood_min_today,battery_pct AS batt_pct,battery_voltage AS batt_v,
                    recorded_at AS ts
             FROM sensor_readings WHERE site_id=:site ORDER BY recorded_at DESC,id DESC LIMIT 1'
        );
        $latest->execute(['site' => $id]);
        $reading = $latest->fetch() ?: null;
        $planted = (int) $pdo->query(
            "SELECT COALESCE(SUM(quantity),0) FROM planting_records WHERE site_id=" . $pdo->quote($id)
        )->fetchColumn();
        $assessment = $pdo->prepare(
            'SELECT checked_count AS checked,alive_count AS alive,dead_count AS dead,
                    assessed_at AS ts
             FROM seedling_assessments WHERE site_id=:site ORDER BY assessed_at DESC LIMIT 1'
        );
        $assessment->execute(['site' => $id]);
        $visit = $assessment->fetch();
        $checked = $visit ? (int) $visit['checked'] : 0;
        $alive = $visit ? (int) $visit['alive'] : null;
        $rate = $checked > 0 ? (int) round($alive / $checked * 100) : null;
        $survival = [
            'planted' => $planted,
            'rate' => $rate,
            'alive' => $alive,
            'checked' => $checked ?: null,
            'lastVisit' => $visit['ts'] ?? null,
        ];
        $alerts = self::alertsForSite($site, $reading, $survival);
        $status = 'green';
        foreach ($alerts as $alert) {
            if ($alert['level'] === 'red') {
                $status = 'red';
                break;
            }
            if ($alert['level'] === 'amber') {
                $status = 'amber';
            }
        }
        $exact = $role === 'lead';
        $carbon = null;
        if ($alive !== null && $checked > 0) {
            $estimated = (int) round($alive / $checked * $planted);
            $earliest = $pdo->prepare(
                'SELECT planting_date FROM planting_records WHERE site_id=:site ORDER BY planting_date ASC LIMIT 1'
            );
            $earliest->execute(['site' => $id]);
            $date = $earliest->fetchColumn();
            $ageYears = $date ? max(0, (time() - strtotime((string) $date . ' 00:00:00')) / 31557600) : 0;
            $bands = [
                ['max' => 1, 'low' => 0.2, 'mid' => 0.5, 'high' => 1.0],
                ['max' => 3, 'low' => 1.0, 'mid' => 3.0, 'high' => 6.0],
                ['max' => 10, 'low' => 8.0, 'mid' => 20.0, 'high' => 40.0],
                ['max' => 99, 'low' => 30.0, 'mid' => 70.0, 'high' => 130.0],
            ];
            $band = $bands[count($bands) - 1];
            foreach ($bands as $candidate) {
                if ($ageYears <= $candidate['max']) {
                    $band = $candidate;
                    break;
                }
            }
            $carbon = [
                'low' => (int) round($estimated * $band['low']),
                'medium' => (int) round($estimated * $band['mid']),
                'high' => (int) round($estimated * $band['high']),
                'unit' => 'kg CO2e (range)', 'note' => 'Estimate only. Not verified. Not a tradable credit.'];
        }
        return [
            'id' => $id,
            'name' => (string) $site['name'],
            'dataMode' => ((int) $site['is_demo']) === 1 ? 'demonstration' : 'field',
            'lat' => $exact ? (float) $site['lat'] : round((float) $site['lat'], 2),
            'lon' => $exact ? (float) $site['lon'] : round((float) $site['lon'], 2),
            'locationNote' => $exact ? 'exact' : 'rounded for protection',
            'status' => $status,
            'alerts' => $alerts,
            'survival' => $survival,
            'latest' => $reading ? self::serializeReading($reading) : null,
            'carbon' => $carbon,
        ];
    }

    private static function alertsForSite(array $site, ?array $reading, array $survival): array
    {
        $alerts = [];
        if (($survival['rate'] ?? null) !== null && $survival['rate'] < 50) {
            $alerts[] = ['level' => 'red', 'text' => "Survival is {$survival['rate']}% at last check"];
        }
        if (!$reading) {
            $alerts[] = ['level' => 'amber', 'text' => 'No sensor data yet'];
            return $alerts;
        }
        $recorded = strtotime((string) $reading['ts']) ?: 0;
        $hours = (time() - $recorded) / 3600;
        if ($hours > 6) {
            $alerts[] = ['level' => 'amber', 'text' => 'Device silent for ' . (int) round($hours) . ' h'];
        }
        if ((float) $reading['temp_c'] > 35) {
            $alerts[] = ['level' => 'red', 'text' => 'Water is hot (' . $reading['temp_c'] . ' °C)'];
        }
        if ((int) $reading['batt_pct'] < 20) {
            $alerts[] = ['level' => 'amber', 'text' => 'Battery low (' . $reading['batt_pct'] . '%)'];
        }
        if ((int) $reading['flood_min_today'] > 20 * 60) {
            $alerts[] = ['level' => 'amber', 'text' => 'Flooded more than 20 h today'];
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            'SELECT salinity_index FROM sensor_readings WHERE site_id=:site
             ORDER BY recorded_at DESC LIMIT 6'
        );
        $stmt->execute(['site' => $site['id']]);
        $values = array_map('floatval', array_column($stmt->fetchAll(), 'salinity_index'));
        if (count($values) > 1 && max($values) - min($values) > 25) {
            $alerts[] = ['level' => 'red', 'text' => 'Saltiness changed suddenly (shows change only, not a lab value)'];
        }
        return $alerts;
    }

    private static function siteReadings(string $id): never
    {
        $days = max(1, min(365, (int) (Request::query('days', 3))));
        $stmt = Database::connection()->prepare(
            'SELECT temperature_c AS temp_c,water_level_cm AS level_cm,salinity_index,
                    flood_min_today,battery_pct AS batt_pct,battery_voltage AS batt_v,
                    recorded_at AS ts
             FROM sensor_readings
             WHERE site_id=:site AND recorded_at >= DATE_SUB(UTC_TIMESTAMP(),INTERVAL :days DAY)
             ORDER BY recorded_at ASC'
        );
        $stmt->bindValue('site', $id);
        $stmt->bindValue('days', $days, PDO::PARAM_INT);
        $stmt->execute();
        Response::json(array_map([self::class, 'serializeReading'], $stmt->fetchAll()));
    }

    private static function serializeReading(array $row): array
    {
        foreach ($row as $key => $value) {
            if (in_array($key, ['temp_c', 'level_cm', 'salinity_index', 'batt_v'], true) && $value !== null) {
                $row[$key] = (float) $value;
            } elseif (in_array($key, ['flood_min_today', 'batt_pct'], true) && $value !== null) {
                $row[$key] = (int) $value;
            }
        }
        return $row;
    }

    private static function siteRecords(string $id): never
    {
        $pdo = Database::connection();
        $plantings = $pdo->prepare(
            'SELECT pr.id,pr.site_id AS site,pr.planting_date AS date,pr.species,pr.quantity AS number,
                    pr.planting_method AS method
             FROM planting_records pr WHERE pr.site_id=:site ORDER BY pr.planting_date DESC'
        );
        $plantings->execute(['site' => $id]);
        $visits = $pdo->prepare(
            'SELECT id,site_id AS site,assessed_at AS ts,checked_count AS checked,alive_count AS alive,
                    dead_count AS dead,height_cm,notes,source
             FROM seedling_assessments WHERE site_id=:site ORDER BY assessed_at DESC'
        );
        $visits->execute(['site' => $id]);
        Response::json([
            'plantings' => $plantings->fetchAll(),
            'visits' => $visits->fetchAll(),
        ]);
    }

    private static function alerts(): never
    {
        $pdo = Database::connection();
        $sites = $pdo->query('SELECT id,name,latitude AS lat,longitude AS lon,is_demo FROM restoration_sites')->fetchAll();
        $output = [];
        foreach ($sites as $site) {
            $public = self::publicSite($site, 'lead');
            foreach ($public['alerts'] as $alert) {
                $output[] = ['site' => $site['id'], 'name' => $site['name'], ...$alert];
            }
        }
        Response::json($output);
    }

    private static function devices(): never
    {
        $pdo = Database::connection();
        $stmt = $pdo->query(
            'SELECT s.id AS site,s.name,
                    sr.recorded_at AS lastSeen,sr.battery_pct AS batt_pct,
                    TIMESTAMPDIFF(MINUTE,sr.recorded_at,UTC_TIMESTAMP())/60 AS hoursAgo
             FROM restoration_sites s
             LEFT JOIN sensor_readings sr ON sr.id=(
               SELECT sr2.id FROM sensor_readings sr2 WHERE sr2.site_id=s.id
               ORDER BY sr2.recorded_at DESC LIMIT 1
             )
             ORDER BY s.name'
        );
        $devices = $stmt->fetchAll();
        foreach ($devices as &$device) {
            $device['hoursAgo'] = $device['lastSeen'] ? round((float) $device['hoursAgo'], 1) : null;
            $device['batt_pct'] = $device['batt_pct'] !== null ? (int) $device['batt_pct'] : null;
        }
        Response::json($devices);
    }

    private static function provisionDevice(): never
    {
        $body = Request::body();
        $siteId = trim((string) ($body['site'] ?? $body['site_id'] ?? ''));
        $id = trim((string) ($body['id'] ?? ''));
        $name = trim((string) ($body['name'] ?? 'ESP32 device'));
        if ($siteId === '') {
            throw new RuntimeException('site is required', 400);
        }
        $pdo = Database::connection();
        $site = $pdo->prepare('SELECT id FROM restoration_sites WHERE id=:id');
        $site->execute(['id' => $siteId]);
        if (!$site->fetchColumn()) {
            throw new RuntimeException('Unknown site', 404);
        }
        if ($id === '') {
            $id = 'ESP32-' . strtoupper(bin2hex(random_bytes(4)));
        }
        $credential = bin2hex(random_bytes(32));
        $pdo->prepare(
            'INSERT INTO devices (id,site_id,name,credential_hash,status,created_at,updated_at)
             VALUES (:id,:site,:name,:credential,"provisioned",UTC_TIMESTAMP(),UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE site_id=VALUES(site_id),name=VALUES(name),
             credential_hash=VALUES(credential_hash),status="provisioned",updated_at=UTC_TIMESTAMP()'
        )->execute([
            'id' => $id,
            'site' => $siteId,
            'name' => $name,
            'credential' => hash('sha256', $credential),
        ]);
        Response::json([
            'ok' => true,
            'device' => ['id' => $id, 'site_id' => $siteId, 'name' => $name],
            'credential' => $credential,
            'warning' => 'Save this credential now. It is not retrievable after this response.',
        ]);
    }

    private static function rotateDeviceCredential(string $id): never
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT id FROM devices WHERE id=:id');
        $stmt->execute(['id' => $id]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('Unknown device', 404);
        }
        $credential = bin2hex(random_bytes(32));
        $pdo->prepare(
            'UPDATE devices SET credential_hash=:credential,status="provisioned",updated_at=UTC_TIMESTAMP()
             WHERE id=:id'
        )->execute(['credential' => hash('sha256', $credential), 'id' => $id]);
        Response::json([
            'ok' => true,
            'device_id' => $id,
            'credential' => $credential,
            'warning' => 'Save this credential now. It is not retrievable after this response.',
        ]);
    }

    private static function deleteRecord(string $kind, string $id): never
    {
        $pdo = Database::connection();
        if ($kind === 'plantings') {
            $stmt = $pdo->prepare('DELETE FROM planting_records WHERE id=:id');
        } else {
            $stmt = $pdo->prepare('DELETE FROM seedling_assessments WHERE id=:id');
        }
        $stmt->execute(['id' => $id]);
        Response::json(['ok' => true]);
    }

    private static function csv(): never
    {
        $pdo = Database::connection();
        $role = 'lead';
        $sites = $pdo->query('SELECT id,name,latitude AS lat,longitude AS lon,is_demo FROM restoration_sites ORDER BY name')->fetchAll();
        $rows = [['site', 'name', 'planted', 'alive_at_last_check', 'checked', 'survival_pct', 'last_visit', 'carbon_low_kgCO2e', 'carbon_mid', 'carbon_high', 'note']];
        foreach ($sites as $site) {
            $public = self::publicSite($site, $role);
            $s = $public['survival'];
            $carbon = $public['carbon'];
            $rows[] = [$site['id'], $site['name'], $s['planted'], $s['alive'] ?? '', $s['checked'] ?? '',
                $s['rate'] ?? '', $s['lastVisit'] ?? '', $carbon['low'] ?? '', $carbon['medium'] ?? '',
                $carbon['high'] ?? '', 'Estimate only. Not verified. Not a tradable credit.'];
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="mikokonect-report.csv"');
        foreach ($rows as $row) {
            echo '"' . implode('","', array_map(static fn ($value) => str_replace('"', '""', (string) $value), $row)) . "\"\n";
        }
        exit;
    }

    private static function readingValues(array $body): array
    {
        $temperature = isset($body['temp_c']) ? (float) $body['temp_c'] : null;
        $level = isset($body['level_cm']) ? (float) $body['level_cm'] : null;
        $salinity = isset($body['salinity_index']) ? (float) $body['salinity_index'] : null;
        $flood = isset($body['flood_min_today']) ? (int) $body['flood_min_today'] : null;
        $batteryPct = isset($body['batt_pct']) ? (int) $body['batt_pct'] : null;
        $batteryV = isset($body['batt_v']) ? (float) $body['batt_v'] : null;
        if ($temperature !== null && ($temperature < -20 || $temperature > 60)) {
            throw new RuntimeException('Temperature reading outside supported range', 400);
        }
        if ($level !== null && ($level < 0 || $level > 1000)) {
            throw new RuntimeException('Water-level reading outside supported range', 400);
        }
        if ($salinity !== null && ($salinity < 0 || $salinity > 100)) {
            throw new RuntimeException('Salinity index outside supported range', 400);
        }
        if ($batteryPct !== null && ($batteryPct < 0 || $batteryPct > 100)) {
            throw new RuntimeException('Battery percentage outside supported range', 400);
        }
        return [
            'temperature' => $temperature,
            'level' => $level,
            'salinity' => $salinity,
            'flood' => $flood,
            'battery_pct' => $batteryPct,
            'battery_v' => $batteryV,
        ];
    }

    private static function mysqlTimestamp(string $timestamp): string
    {
        $date = new \DateTimeImmutable($timestamp);
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf('%s-%s-%s-%s-%s',
            substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4),
            substr($hex, 16, 4), substr($hex, 20));
    }
}
