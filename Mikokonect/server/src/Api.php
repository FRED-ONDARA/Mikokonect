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
            if ($path === '/dashboard' && $method === 'GET') {
                Auth::requireRole('guide');
                self::dashboard();
            }
            if ($path === '/sites' && $method === 'GET') {
                Auth::requireRole('guide');
                self::listSites();
            }
            if ($path === '/sites' && $method === 'POST') {
                Auth::requireRole('lead');
                self::createSite();
            }
            if (preg_match('#^/sites/([^/]+)$#', $path, $matches) && $method === 'PUT') {
                Auth::requireRole('lead');
                self::updateSite(rawurldecode($matches[1]));
            }
            if (preg_match('#^/sites/([^/]+)$#', $path, $matches) && $method === 'DELETE') {
                Auth::requireRole('lead');
                self::deleteSite(rawurldecode($matches[1]));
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
            if ($path === '/alerts' && $method === 'POST') {
                Auth::requireRole('volunteer');
                self::createAlert();
            }
            if (preg_match('#^/alerts/([^/]+)/resolve$#', $path, $matches) && $method === 'PUT') {
                Auth::requireRole('lead');
                self::resolveAlert(rawurldecode($matches[1]));
            }
            if ($path === '/devices' && $method === 'GET') {
                Auth::requireRole('guide');
                self::devices();
            }
            if ($path === '/devices' && $method === 'POST') {
                Auth::requireRole('lead');
                self::provisionDevice();
            }
            if ($path === '/reports' && $method === 'GET') {
                Auth::requireRole('guide');
                self::reports();
            }
            if ($path === '/reports' && $method === 'POST') {
                Auth::requireRole('volunteer');
                self::createReport();
            }
            if (preg_match('#^/reports/([^/]+)/status$#', $path, $matches) && $method === 'PUT') {
                Auth::requireRole('lead');
                self::updateReportStatus(rawurldecode($matches[1]));
            }
            if ($path === '/admin/stats' && $method === 'GET') {
                Auth::requireRole('lead');
                self::adminStats();
            }
            if ($path === '/admin/users' && $method === 'GET') {
                Auth::requireRole('lead');
                self::users();
            }
            if ($path === '/admin/users' && $method === 'POST') {
                Auth::requireRole('lead');
                self::createUser();
            }
            if (preg_match('#^/admin/users/([^/]+)$#', $path, $matches) && $method === 'PUT') {
                Auth::requireRole('lead');
                self::updateUser(rawurldecode($matches[1]));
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
            if (preg_match('#^/records/(plantings|visits)/([^/]+)$#', $path, $matches) && $method === 'PUT') {
                Auth::requireRole('lead');
                self::updateRecord($matches[1], rawurldecode($matches[2]));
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
        $password = (string) ($b['password'] ?? '');
        if ($name === '' || strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($password) < 12 || $organization === '' || $plantationName === '' || $plantationLocation === '') {
            throw new RuntimeException('A valid email, 12-character password, name, organization and plantation details are required', 400);
        }

        $pdo = Database::connection();
        $roleStmt = $pdo->prepare('SELECT id FROM roles WHERE name=:name');
        $roleStmt->execute(['name' => 'volunteer']);
        $roleId = $roleStmt->fetchColumn();
        if (!$roleId) {
            throw new RuntimeException('Invalid role', 400);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO users (id,name,email,password_hash,organization,plantation_name,plantation_location,role_id,is_active,created_at,updated_at)
             VALUES (:id,:name,:email,:password,:organization,:plantation_name,:plantation_location,:role,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
        );
        try {
            $stmt->execute([
                'id' => self::uuid(), 'name' => $name, 'email' => $email,
                'password' => password_hash($password, PASSWORD_DEFAULT),
                'organization' => $organization, 'plantation_name' => $plantationName,
                'plantation_location' => $plantationLocation, 'role' => $roleId,
            ]);
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new RuntimeException('An account with this email already exists', 409);
            }
            throw $exception;
        }
        Response::json([
            'ok' => true,
            'role' => 'volunteer',
            'name' => $name,
            'organization' => $organization,
            'plantationName' => $plantationName,
            'plantationLocation' => $plantationLocation,
            'message' => 'Registration complete. Sign in with your email and password.',
        ]);
    }

    private static function createReading(): never
    {
        $b = Request::body();
        $siteId = trim((string) ($b['site'] ?? ''));
        $deviceId = trim((string) ($b['device_id'] ?? ''));
        if ($siteId === '' || $deviceId === '' || !isset($b['ts'])) {
            throw new RuntimeException('site, device_id and ts are required', 400);
        }
        $pdo = Database::connection();
        $siteStmt = $pdo->prepare('SELECT id FROM restoration_sites WHERE id=:id AND is_active=1');
        $siteStmt->execute(['id' => $siteId]);
        if (!$siteStmt->fetchColumn()) {
            throw new RuntimeException('Unknown site. Create it first.', 404);
        }

        $values = self::readingValues($b);
        $sequence = isset($b['sequence']) && $b['sequence'] !== ''
            ? (string) $b['sequence']
            : hash('sha256', implode('|', [$siteId, $deviceId, (string) $b['ts'], json_encode($values)]));
        if (strlen($sequence) > 64) {
            throw new RuntimeException('sequence must not exceed 64 characters', 400);
        }
        $identity = Auth::deviceIdentity();
        $deviceStmt = $pdo->prepare('SELECT id,site_id FROM devices WHERE id=:id AND status!="disabled"');
        $deviceStmt->execute(['id' => $deviceId]);
        $device = $deviceStmt->fetch();
        if (!$device || (string) $device['site_id'] !== $siteId
            || ($identity['id'] !== null && $identity['id'] !== $deviceId)
            || ($identity['site_id'] !== null && $identity['site_id'] !== $siteId)) {
            throw new RuntimeException('Device is unknown or assigned to another site', 403);
        }
        $firmware = isset($b['firmware_version']) ? substr((string) $b['firmware_version'], 0, 32) : null;
        $timestamp = self::mysqlTimestamp((string) $b['ts']);
        $duplicate = Database::transaction(static function (PDO $pdo) use ($siteId, $deviceId, $sequence, $values, $firmware, $timestamp): bool {
            $stmt = $pdo->prepare(
                'INSERT IGNORE INTO sensor_readings
                 (site_id,device_id,reading_sequence,temperature_c,water_level_cm,salinity_index,
                  flood_min_today,battery_pct,battery_voltage,firmware_version,quality_status,origin,recorded_at,received_at)
                 VALUES (:site,:device,:sequence,:temperature,:level,:salinity,:flood,:battery_pct,:battery_v,:firmware,"measured","hardware",:recorded,UTC_TIMESTAMP())'
            );
            $stmt->execute([
                'site' => $siteId, 'device' => $deviceId, 'sequence' => $sequence,
                'temperature' => $values['temperature'], 'level' => $values['level'],
                'salinity' => $values['salinity'], 'flood' => $values['flood'],
                'battery_pct' => $values['battery_pct'], 'battery_v' => $values['battery_v'],
                'firmware' => $firmware, 'recorded' => $timestamp,
            ]);
            $duplicate = $stmt->rowCount() === 0;
            $pdo->prepare(
                'UPDATE devices SET last_seen_at=UTC_TIMESTAMP(),battery_pct=:battery,status="online",
                 firmware_version=COALESCE(:firmware,firmware_version) WHERE id=:device'
            )->execute(['battery' => $values['battery_pct'], 'firmware' => $firmware, 'device' => $deviceId]);
            return $duplicate;
        });
        Response::json(['ok' => true, 'duplicate' => $duplicate]);
    }

    private static function createVisit(string $source): never
    {
        $b = Request::body();
        if (!isset($b['site'], $b['alive'])) {
            throw new RuntimeException('site and alive required', 400);
        }
        $siteId = trim((string) $b['site']);
        $checked = filter_var($b['checked'] ?? null, FILTER_VALIDATE_INT);
        $alive = filter_var($b['alive'], FILTER_VALIDATE_INT);
        $dead = filter_var($b['dead'] ?? null, FILTER_VALIDATE_INT);
        if ($checked === false || $alive === false || ($b['dead'] ?? null) !== null && $dead === false
            || $checked === null || $alive === null) {
            throw new RuntimeException('Assessment counts must be integers', 400);
        }
        $dead = $dead === false || $dead === null ? max(0, $checked - $alive) : $dead;
        if ($checked < 0 || $alive < 0 || $dead < 0 || $alive > $checked || $dead > $checked) {
            throw new RuntimeException('Invalid assessment counts', 400);
        }
        $pdo = Database::connection();
        $siteStmt = $pdo->prepare('SELECT id FROM restoration_sites WHERE id=:id AND is_active=1');
        $siteStmt->execute(['id' => $siteId]);
        if (!$siteStmt->fetchColumn()) {
            throw new RuntimeException('Unknown site', 404);
        }
        $key = trim((string) ($b['idempotencyKey'] ?? ''));
        if (strlen($key) > 64) {
            throw new RuntimeException('idempotencyKey must not exceed 64 characters', 400);
        }
        $id = self::uuid();
        $actor = Auth::session();
        $result = Database::transaction(static function (PDO $pdo) use ($b, $id, $siteId, $checked, $alive, $dead, $source, $key, $actor): array {
            $stmt = $pdo->prepare(
                'INSERT IGNORE INTO seedling_assessments
                 (id,site_id,assessed_at,checked_count,alive_count,dead_count,height_cm,notes,assessor_user_id,source,idempotency_key,created_at)
                 VALUES (:id,:site,:assessed,:checked,:alive,:dead,:height,:notes,:user_id,:source,:idempotency_key,UTC_TIMESTAMP())'
            );
            $stmt->execute([
                'id' => $id, 'site' => $siteId,
                'assessed' => isset($b['ts']) ? self::mysqlTimestamp((string) $b['ts']) : gmdate('Y-m-d H:i:s'),
                'checked' => $checked, 'alive' => $alive, 'dead' => $dead,
                'height' => self::optionalNumber($b, 'height_cm', 0, 10000),
                'notes' => substr((string) ($b['notes'] ?? ''), 0, 4000),
                'user_id' => $actor['user_id'] ?? null,
                'source' => $source, 'idempotency_key' => $key !== '' ? $key : null,
            ]);
            if ($stmt->rowCount() === 0) {
                if ($key === '') {
                    throw new RuntimeException('Condition check could not be saved', 500);
                }
                $existing = $pdo->prepare('SELECT id FROM seedling_assessments WHERE idempotency_key=:key');
                $existing->execute(['key' => $key]);
                $existingId = $existing->fetchColumn();
                if (!$existingId) {
                    throw new RuntimeException('Condition check could not be saved', 500);
                }
                return ['id' => $existingId, 'duplicate' => true];
            }
            self::audit($pdo, 'create', 'condition_check', $id);
            return ['id' => $id, 'duplicate' => false];
        });
        Response::json(['ok' => true, ...$result], $result['duplicate'] ? 200 : 201);
    }

    private static function createPlanting(): never
    {
        $b = Request::body();
        $site = trim((string) ($b['site'] ?? ''));
        $quantity = filter_var($b['number'] ?? null, FILTER_VALIDATE_INT);
        if ($site === '' || $quantity === false || $quantity <= 0) {
            throw new RuntimeException('site and number required', 400);
        }
        $pdo = Database::connection();
        $date = (string) ($b['date'] ?? gmdate('Y-m-d'));
        self::dashboardDate($date, 'date');
        $species = trim((string) ($b['species'] ?? 'unknown'));
        if ($species === '' || strlen($species) > 190) {
            throw new RuntimeException('species must be between 1 and 190 characters', 400);
        }
        $method = substr(trim((string) ($b['method'] ?? '')), 0, 190);
        $key = trim((string) ($b['idempotencyKey'] ?? ''));
        if (strlen($key) > 64) {
            throw new RuntimeException('idempotencyKey must not exceed 64 characters', 400);
        }
        $batchId = self::uuid();
        $id = self::uuid();
        $actor = Auth::session();
        $result = Database::transaction(static function (PDO $pdo) use ($site, $quantity, $date, $species, $method, $key, $batchId, $id, $actor): array {
            $siteCheck = $pdo->prepare('SELECT id FROM restoration_sites WHERE id=:site AND is_active=1');
            $siteCheck->execute(['site' => $site]);
            if (!$siteCheck->fetchColumn()) {
                throw new RuntimeException('Unknown site', 404);
            }
            if ($key !== '') {
                $existing = $pdo->prepare('SELECT id FROM planting_records WHERE idempotency_key=:key');
                $existing->execute(['key' => $key]);
                if ($existingId = $existing->fetchColumn()) {
                    return ['id' => $existingId, 'duplicate' => true];
                }
            }
            $speciesStmt = $pdo->prepare(
                'INSERT INTO mangrove_species (name,created_at) VALUES (:name,UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)'
            );
            $speciesStmt->execute(['name' => $species]);
            $speciesId = (int) $pdo->lastInsertId();
            $pdo->prepare(
                'INSERT INTO planting_batches (id,site_id,species,planted_at,responsible_user_id,created_at)
                 VALUES (:id,:site,:species,:date,:user_id,UTC_TIMESTAMP())'
            )->execute(['id' => $batchId, 'site' => $site, 'species' => $species, 'date' => $date, 'user_id' => $actor['user_id'] ?? null]);
            $pdo->prepare(
                'INSERT INTO planting_records
                 (id,batch_id,site_id,planting_date,species,species_id,quantity,planting_method,responsible_user_id,idempotency_key,created_at)
                 VALUES (:id,:batch,:site,:date,:species,:species_id,:quantity,:method,:user_id,:idempotency_key,UTC_TIMESTAMP())'
            )->execute([
                'id' => $id, 'batch' => $batchId, 'site' => $site, 'date' => $date, 'species' => $species,
                'species_id' => $speciesId, 'quantity' => $quantity, 'method' => $method,
                'user_id' => $actor['user_id'] ?? null, 'idempotency_key' => $key !== '' ? $key : null,
            ]);
            self::audit($pdo, 'create', 'planting', $id);
            return ['id' => $id, 'duplicate' => false];
        });
        Response::json(['ok' => true, ...$result], $result['duplicate'] ? 200 : 201);
    }

    private static function createSite(): never
    {
        $b = Request::body();
        $id = trim((string) ($b['id'] ?? ''));
        [$name, $lat, $lon] = self::validateSiteInput($b, $id);
        try {
            Database::transaction(static function (PDO $pdo) use ($id, $name, $lat, $lon): void {
                $pdo->prepare(
                    'INSERT INTO restoration_sites (id,name,latitude,longitude,data_mode,is_active,created_at,updated_at)
                     VALUES (:id,:name,:lat,:lon,"field",1,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
                )->execute(['id' => $id, 'name' => $name, 'lat' => $lat, 'lon' => $lon]);
                self::audit($pdo, 'create', 'site', $id);
            });
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new RuntimeException('A site with this ID already exists. Use PUT to update it.', 409);
            }
            throw $exception;
        }
        Response::json(['ok' => true, 'id' => $id], 201);
    }

    private static function validateSiteInput(array $body, string $id): array
    {
        $name = trim((string) ($body['name'] ?? ''));
        if ($id === '' || strlen($id) > 64 || !preg_match('/^[A-Za-z0-9._-]+$/', $id)) {
            throw new RuntimeException('Site ID must be 1-64 letters, numbers, dots, underscores or hyphens', 400);
        }
        if ($name === '' || strlen($name) > 190) {
            throw new RuntimeException('Site name must be between 1 and 190 characters', 400);
        }
        foreach (['lat', 'lon'] as $key) {
            if (!isset($body[$key]) || !is_numeric($body[$key]) || !is_finite((float) $body[$key])) {
                throw new RuntimeException('Valid latitude and longitude are required', 400);
            }
        }
        $lat = (float) $body['lat'];
        $lon = (float) $body['lon'];
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            throw new RuntimeException('Coordinates are outside their valid range', 400);
        }
        return [$name, $lat, $lon];
    }

    private static function updateSite(string $id): never
    {
        $body = Request::body();
        [$name, $lat, $lon] = self::validateSiteInput($body, $id);
        $pdo = Database::connection();
        Database::transaction(static function (PDO $pdo) use ($name, $lat, $lon, $id): void {
            $stmt = $pdo->prepare(
                'UPDATE restoration_sites SET name=:name,latitude=:lat,longitude=:lon,updated_at=UTC_TIMESTAMP()
                 WHERE id=:id AND is_active=1'
            );
            $stmt->execute(['name' => $name, 'lat' => $lat, 'lon' => $lon, 'id' => $id]);
            if (!$stmt->rowCount()) {
                $exists = $pdo->prepare('SELECT id FROM restoration_sites WHERE id=:id AND is_active=1');
                $exists->execute(['id' => $id]);
                if (!$exists->fetchColumn()) {
                    throw new RuntimeException('Site not found', 404);
                }
            }
            self::audit($pdo, 'update', 'site', $id);
        });
        Response::json(['ok' => true]);
    }

    private static function deleteSite(string $id): never
    {
        $pdo = Database::connection();
        Database::transaction(static function (PDO $pdo) use ($id): void {
            $stmt = $pdo->prepare(
                'UPDATE restoration_sites SET is_active=0,updated_at=UTC_TIMESTAMP()
                 WHERE id=:id AND is_active=1'
            );
            $stmt->execute(['id' => $id]);
            if (!$stmt->rowCount()) {
                throw new RuntimeException('Site not found', 404);
            }
            self::audit($pdo, 'archive', 'site', $id);
        });
        Response::json(['ok' => true, 'archived' => true]);
    }

    private static function dashboard(): never
    {
        $pdo = Database::connection();
        $mode = (string) Request::query('mode', 'auto');
        if (!in_array($mode, ['auto', 'live', 'demonstration'], true)) {
            throw new RuntimeException('mode must be auto, live or demonstration', 400);
        }
        $from = self::dashboardDate(Request::query('from'), 'from');
        $to = self::dashboardDate(Request::query('to'), 'to');
        if ($from && $to && $from > $to) {
            throw new RuntimeException('from must not be after to', 400);
        }
        $requestedSitesRaw = Request::query('siteIds');
        $requestedSites = $requestedSitesRaw === null ? null : array_values(array_filter(
            array_map('trim', explode(',', (string) $requestedSitesRaw)),
            static fn (string $id): bool => $id !== ''
        ));
        if ($mode === 'auto') {
            $hasFieldRecords = (bool) $pdo->query(
                'SELECT EXISTS(SELECT 1 FROM sensor_readings r JOIN restoration_sites s ON s.id=r.site_id WHERE s.is_active=1 AND s.data_mode="field")
                 OR EXISTS(SELECT 1 FROM planting_records p JOIN restoration_sites s ON s.id=p.site_id WHERE s.is_active=1 AND s.data_mode="field")
                 OR EXISTS(SELECT 1 FROM seedling_assessments a JOIN restoration_sites s ON s.id=a.site_id WHERE s.is_active=1 AND s.data_mode="field")
                 OR EXISTS(SELECT 1 FROM field_reports f JOIN restoration_sites s ON s.id=f.site_id WHERE s.is_active=1 AND s.data_mode="field")'
            )->fetchColumn();
            $mode = $hasFieldRecords ? 'live' : 'demonstration';
        }
        $dataMode = $mode === 'live' ? 'field' : 'demonstration';
        $siteSql = 'SELECT id,name,latitude AS lat,longitude AS lon,data_mode
                    FROM restoration_sites WHERE is_active=1 AND data_mode=:mode';
        $siteParams = ['mode' => $dataMode];
        if ($requestedSites !== null) {
            if (!$requestedSites) {
                $siteSql .= ' AND 1=0';
            } else {
                $holders = [];
                foreach ($requestedSites as $index => $siteId) {
                    $key = 'site_' . $index;
                    $holders[] = ':' . $key;
                    $siteParams[$key] = $siteId;
                }
                $siteSql .= ' AND id IN (' . implode(',', $holders) . ')';
            }
        }
        $siteSql .= ' ORDER BY name';
        $siteStmt = $pdo->prepare($siteSql);
        $siteStmt->execute($siteParams);
        $siteRows = $siteStmt->fetchAll();
        $role = Auth::requireRole('guide')['role'];
        $sites = array_map(static fn (array $site): array => self::publicSite($site, $role), $siteRows);
        $siteIds = array_column($siteRows, 'id');
        $placeholders = [];
        $params = [];
        foreach ($siteIds as $index => $siteId) {
            $key = 'selected_site_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $siteId;
        }
        $inClause = $placeholders ? implode(',', $placeholders) : "''";
        $range = '';
        if ($from) {
            $range .= ' AND recorded_at>=:from_date';
        }
        if ($to) {
            $range .= ' AND recorded_at<DATE_ADD(:to_date, INTERVAL 1 DAY)';
        }
        $readingParams = $params;
        if ($from) {
            $readingParams['from_date'] = $from . ' 00:00:00';
        }
        if ($to) {
            $readingParams['to_date'] = $to . ' 00:00:00';
        }
        $readingStmt = $pdo->prepare(
            "SELECT site_id AS site,temperature_c AS temp_c,water_level_cm AS level_cm,
                    salinity_index,flood_min_today,battery_pct AS batt_pct,battery_voltage AS batt_v,
                    origin,recorded_at AS ts
             FROM sensor_readings WHERE site_id IN ({$inClause}){$range}
             ORDER BY recorded_at ASC LIMIT 5000"
        );
        $readingStmt->execute($readingParams);
        $readings = array_map(static function (array $row): array {
            $row = self::serializeReading($row);
            $row['ts'] = self::isoTimestamp((string) $row['ts']);
            return $row;
        }, $readingStmt->fetchAll());
        $recordRange = '';
        if ($from) {
            $recordRange .= ' AND planting_date>=:from_date';
        }
        if ($to) {
            $recordRange .= ' AND planting_date<=:to_date';
        }
        $plantingParams = $params;
        if ($from) {
            $plantingParams['from_date'] = $from;
        }
        if ($to) {
            $plantingParams['to_date'] = $to;
        }
        $plantingStmt = $pdo->prepare(
            "SELECT id,site_id AS site,planting_date AS date,species,quantity AS number,planting_method AS method
             FROM planting_records WHERE site_id IN ({$inClause}){$recordRange} ORDER BY planting_date"
        );
        $plantingStmt->execute($plantingParams);
        $plantings = $plantingStmt->fetchAll();
        $visitRange = '';
        if ($from) {
            $visitRange .= ' AND assessed_at>=:from_date';
        }
        if ($to) {
            $visitRange .= ' AND assessed_at<DATE_ADD(:to_date, INTERVAL 1 DAY)';
        }
        $visitParams = $params;
        if ($from) {
            $visitParams['from_date'] = $from . ' 00:00:00';
        }
        if ($to) {
            $visitParams['to_date'] = $to . ' 00:00:00';
        }
        $visitStmt = $pdo->prepare(
            "SELECT id,site_id AS site,assessed_at AS ts,checked_count AS checked,alive_count AS alive,
                    dead_count AS dead,notes
             FROM seedling_assessments WHERE site_id IN ({$inClause}){$visitRange} ORDER BY assessed_at"
        );
        $visitStmt->execute($visitParams);
        $visits = $visitStmt->fetchAll();
        foreach ($visits as &$visit) {
            $visit['ts'] = self::isoTimestamp((string) $visit['ts']);
        }
        $reportRange = '';
        if ($from) {
            $reportRange .= ' AND reported_at>=:from_date';
        }
        if ($to) {
            $reportRange .= ' AND reported_at<DATE_ADD(:to_date, INTERVAL 1 DAY)';
        }
        $reportParams = $visitParams;
        $reportStmt = $pdo->prepare(
            "SELECT id,site_id AS site,report_type AS type,status,observations,reported_at AS ts
             FROM field_reports WHERE site_id IN ({$inClause}){$reportRange} ORDER BY reported_at"
        );
        $reportStmt->execute($reportParams);
        $reports = $reportStmt->fetchAll();
        foreach ($reports as &$report) {
            $report['ts'] = self::isoTimestamp((string) $report['ts']);
        }
        $planted = array_sum(array_map(static fn (array $row): int => (int) $row['number'], $plantings));
        $speciesDistribution = [];
        foreach ($plantings as $planting) {
            $species = (string) ($planting['species'] ?: 'Unknown');
            $speciesDistribution[$species] = ($speciesDistribution[$species] ?? 0) + (int) $planting['number'];
        }
        $latestBySite = [];
        foreach ($visits as $visit) {
            if (!isset($latestBySite[$visit['site']]) || $latestBySite[$visit['site']]['ts'] < $visit['ts']) {
                $latestBySite[$visit['site']] = $visit;
            }
        }
        $checked = array_sum(array_map(static fn (array $row): int => (int) $row['checked'], $latestBySite));
        $alive = array_sum(array_map(static fn (array $row): int => (int) $row['alive'], $latestBySite));
        $metric = static function (string $key) use ($readings, $siteIds): ?array {
            $rows = array_values(array_filter($readings, static fn (array $row): bool => $row[$key] !== null));
            if (!$rows) {
                return null;
            }
            $latest = $rows[count($rows) - 1];
            return [
                'value' => (float) $latest[$key], 'reportedAt' => $latest['ts'],
                'siteCount' => count($siteIds), 'sitesReporting' => count(array_unique(array_column($rows, 'site'))),
            ];
        };
        $activeAlerts = [];
        foreach ($sites as $site) {
            foreach ($site['alerts'] as $alert) {
                $activeAlerts[] = ['site' => $site['id'], 'name' => $site['name'], ...$alert];
            }
        }
        $summary = [
            'siteCount' => count($sites), 'planted' => $planted, 'plantingRecords' => count($plantings),
            'alive' => $alive, 'checked' => $checked, 'survivalRate' => $checked > 0 ? (int) round($alive / $checked * 100) : null,
            'conditionChecks' => count($visits), 'speciesDistribution' => $speciesDistribution,
            'readingCounts' => [
                'all' => count($readings),
                'temperature' => count(array_filter($readings, static fn (array $row): bool => $row['temp_c'] !== null)),
                'waterLevel' => count(array_filter($readings, static fn (array $row): bool => $row['level_cm'] !== null)),
            ],
            'temperature' => $metric('temp_c'), 'waterLevel' => $metric('level_cm'),
        ];
        $deviceStmt = $pdo->prepare(
            "SELECT d.id,d.name,d.site_id AS site,s.name AS siteName,d.status,d.last_seen_at AS lastSeen,
                    d.battery_pct AS batt_pct,
                    TIMESTAMPDIFF(MINUTE,d.last_seen_at,UTC_TIMESTAMP())/60 AS hoursAgo
             FROM devices d JOIN restoration_sites s ON s.id=d.site_id
             WHERE s.is_active=1 AND s.data_mode=:mode AND d.site_id IN ({$inClause})
             ORDER BY s.name,d.name"
        );
        $deviceStmt->execute(['mode' => $dataMode] + $params);
        $devices = $deviceStmt->fetchAll();
        foreach ($devices as &$device) {
            $device['hoursAgo'] = $device['lastSeen'] ? round((float) $device['hoursAgo'], 1) : null;
            $device['batt_pct'] = $device['batt_pct'] !== null ? (int) $device['batt_pct'] : null;
            if ($device['lastSeen']) {
                $device['lastSeen'] = self::isoTimestamp((string) $device['lastSeen']);
            }
        }
        unset($device);
        $storedAlertSql = "SELECT a.id,a.site_id AS site,s.name,a.severity,a.message,a.status,a.triggered_at AS triggeredAt
                           FROM environmental_alerts a JOIN restoration_sites s ON s.id=a.site_id
                           WHERE a.status!=\"resolved\" AND s.is_active=1 AND s.data_mode=:mode
                             AND a.site_id IN ({$inClause})";
        $alertParams = ['mode' => $dataMode] + $params;
        if ($from) {
            $storedAlertSql .= ' AND a.triggered_at>=:alert_from';
            $alertParams['alert_from'] = $from . ' 00:00:00';
        }
        if ($to) {
            $storedAlertSql .= ' AND a.triggered_at<DATE_ADD(:alert_to, INTERVAL 1 DAY)';
            $alertParams['alert_to'] = $to . ' 00:00:00';
        }
        $storedAlertStmt = $pdo->prepare($storedAlertSql . ' ORDER BY a.triggered_at DESC');
        $storedAlertStmt->execute($alertParams);
        foreach ($storedAlertStmt->fetchAll() as $alert) {
            $activeAlerts[] = [
                'id' => (int) $alert['id'], 'site' => $alert['site'], 'name' => $alert['name'],
                'level' => $alert['severity'] === 'critical' ? 'red' : 'amber',
                'text' => $alert['message'], 'status' => $alert['status'],
                'triggeredAt' => self::isoTimestamp((string) $alert['triggeredAt']),
            ];
        }
        $summary['activeAlerts'] = count($activeAlerts);
        $summary['deviceCount'] = count($devices);
        $summary['onlineDevices'] = count(array_filter($devices, static fn (array $device): bool => $device['status'] === 'online'));
        Response::json([
            'sourceMode' => $dataMode === 'field' ? 'live' : 'demonstration',
            'filters' => ['mode' => $mode, 'siteIds' => $requestedSites, 'from' => $from, 'to' => $to],
            'summary' => $summary, 'sites' => $sites, 'readings' => $readings,
            'plantings' => $plantings, 'visits' => $visits, 'reports' => $reports,
            'alerts' => $activeAlerts, 'devices' => $devices,
        ]);
    }

    private static function listSites(): never
    {
        $pdo = Database::connection();
        $role = Auth::requireRole('guide')['role'];
        $sites = $pdo->query(
            'SELECT id,name,latitude AS lat,longitude AS lon,data_mode,is_active
             FROM restoration_sites WHERE is_active=1 ORDER BY name'
        )->fetchAll();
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
        $plantedStmt = $pdo->prepare('SELECT COALESCE(SUM(quantity),0) FROM planting_records WHERE site_id=:site');
        $plantedStmt->execute(['site' => $id]);
        $planted = (int) $plantedStmt->fetchColumn();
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
            'dataMode' => (string) ($site['data_mode'] ?? 'field'),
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
        $sites = $pdo->query(
            'SELECT id,name,latitude AS lat,longitude AS lon,data_mode
             FROM restoration_sites WHERE is_active=1'
        )->fetchAll();
        $output = [];
        foreach ($sites as $site) {
            $public = self::publicSite($site, 'lead');
            foreach ($public['alerts'] as $alert) {
                $output[] = ['site' => $site['id'], 'name' => $site['name'], ...$alert];
            }
        }
        $stored = $pdo->query(
            'SELECT a.id,a.site_id AS site,s.name,a.severity,a.message,a.status,a.triggered_at AS triggeredAt
             FROM environmental_alerts a JOIN restoration_sites s ON s.id=a.site_id
             WHERE a.status!="resolved" AND s.is_active=1 ORDER BY a.triggered_at DESC'
        )->fetchAll();
        foreach ($stored as $alert) {
            $output[] = [
                'id' => (int) $alert['id'], 'site' => $alert['site'], 'name' => $alert['name'],
                'level' => $alert['severity'] === 'critical' ? 'red' : 'amber',
                'text' => $alert['message'], 'status' => $alert['status'],
                'triggeredAt' => self::isoTimestamp((string) $alert['triggeredAt']),
            ];
        }
        Response::json($output);
    }

    private static function devices(): never
    {
        $pdo = Database::connection();
        $stmt = $pdo->query(
            'SELECT d.id,d.name,d.site_id AS site,s.name AS siteName,d.status,
                    d.last_seen_at AS lastSeen,d.battery_pct AS batt_pct,
                    TIMESTAMPDIFF(MINUTE,d.last_seen_at,UTC_TIMESTAMP())/60 AS hoursAgo
             FROM devices d JOIN restoration_sites s ON s.id=d.site_id
             WHERE s.is_active=1 ORDER BY s.name,d.name'
        );
        $devices = $stmt->fetchAll();
        foreach ($devices as &$device) {
            $device['hoursAgo'] = $device['lastSeen'] ? round((float) $device['hoursAgo'], 1) : null;
            $device['batt_pct'] = $device['batt_pct'] !== null ? (int) $device['batt_pct'] : null;
            if ($device['lastSeen']) {
                $device['lastSeen'] = self::isoTimestamp((string) $device['lastSeen']);
            }
        }
        Response::json($devices);
    }

    private static function provisionDevice(): never
    {
        $body = Request::body();
        $siteId = trim((string) ($body['site'] ?? $body['site_id'] ?? ''));
        $id = trim((string) ($body['id'] ?? ''));
        $name = trim((string) ($body['name'] ?? 'ESP32 device'));
        if ($siteId === '' || strlen($name) > 190) {
            throw new RuntimeException('site is required', 400);
        }
        $pdo = Database::connection();
        $site = $pdo->prepare('SELECT id FROM restoration_sites WHERE id=:id AND is_active=1');
        $site->execute(['id' => $siteId]);
        if (!$site->fetchColumn()) {
            throw new RuntimeException('Unknown site', 404);
        }
        if ($id === '') {
            $id = 'ESP32-' . strtoupper(bin2hex(random_bytes(4)));
        }
        if (strlen($id) > 64 || !preg_match('/^[A-Za-z0-9._-]+$/', $id)) {
            throw new RuntimeException('Device ID contains unsupported characters', 400);
        }
        $credential = bin2hex(random_bytes(32));
        Database::transaction(static function (PDO $pdo) use ($id, $siteId, $name, $credential): void {
            $exists = $pdo->prepare('SELECT id FROM devices WHERE id=:id');
            $exists->execute(['id' => $id]);
            if ($exists->fetchColumn()) {
                throw new RuntimeException('Device ID already exists. Rotate its credential instead.', 409);
            }
            $pdo->prepare(
                'INSERT INTO devices (id,site_id,name,status,created_at,updated_at)
                 VALUES (:id,:site,:name,"provisioned",UTC_TIMESTAMP(),UTC_TIMESTAMP())'
            )->execute(['id' => $id, 'site' => $siteId, 'name' => $name]);
            $pdo->prepare(
                'INSERT INTO device_credentials (id,device_id,credential_hash,is_active,created_at)
                 VALUES (:credential_id,:device,:credential,1,UTC_TIMESTAMP())'
            )->execute([
                'credential_id' => self::uuid(), 'device' => $id,
                'credential' => hash('sha256', $credential),
            ]);
            self::audit($pdo, 'create', 'device', $id);
        });
        Response::json([
            'ok' => true, 'device_id' => $id,
            'credential' => $credential,
            'warning' => 'Save this credential now. It is not retrievable after this response.',
        ], 201);
    }

    private static function rotateDeviceCredential(string $id): never
    {
        $credential = bin2hex(random_bytes(32));
        Database::transaction(static function (PDO $pdo) use ($id, $credential): void {
            $stmt = $pdo->prepare('SELECT id FROM devices WHERE id=:id FOR UPDATE');
            $stmt->execute(['id' => $id]);
            if (!$stmt->fetchColumn()) {
                throw new RuntimeException('Unknown device', 404);
            }
            $pdo->prepare(
                'UPDATE device_credentials SET is_active=0,rotated_at=UTC_TIMESTAMP()
                 WHERE device_id=:id AND is_active=1'
            )->execute(['id' => $id]);
            $pdo->prepare(
                'INSERT INTO device_credentials (id,device_id,credential_hash,is_active,created_at)
                 VALUES (:credential_id,:device,:credential,1,UTC_TIMESTAMP())'
            )->execute([
                'credential_id' => self::uuid(), 'device' => $id,
                'credential' => hash('sha256', $credential),
            ]);
            $pdo->prepare('UPDATE devices SET status="provisioned",updated_at=UTC_TIMESTAMP() WHERE id=:id')
                ->execute(['id' => $id]);
            self::audit($pdo, 'rotate_credential', 'device', $id);
        });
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
        Database::transaction(static function (PDO $pdo) use ($kind, $id): void {
            if ($kind === 'plantings') {
                $find = $pdo->prepare('SELECT batch_id FROM planting_records WHERE id=:id FOR UPDATE');
                $find->execute(['id' => $id]);
                $batchId = $find->fetchColumn();
                $stmt = $pdo->prepare('DELETE FROM planting_records WHERE id=:id');
                $stmt->execute(['id' => $id]);
                if (!$batchId || !$stmt->rowCount()) {
                    throw new RuntimeException('Planting record not found', 404);
                }
                $pdo->prepare(
                    'DELETE FROM planting_batches WHERE id=:batch
                     AND NOT EXISTS (SELECT 1 FROM planting_records WHERE batch_id=:batch_check)'
                )->execute(['batch' => $batchId, 'batch_check' => $batchId]);
            } else {
                $stmt = $pdo->prepare('DELETE FROM seedling_assessments WHERE id=:id');
                $stmt->execute(['id' => $id]);
                if (!$stmt->rowCount()) {
                    throw new RuntimeException('Condition check not found', 404);
                }
            }
            self::audit($pdo, 'delete', $kind === 'plantings' ? 'planting' : 'condition_check', $id);
        });
        Response::json(['ok' => true]);
    }

    private static function updateRecord(string $kind, string $id): never
    {
        $body = Request::body();
        $site = trim((string) ($body['site'] ?? ''));
        if ($site === '') {
            throw new RuntimeException('site is required', 400);
        }
        $siteCheck = Database::connection()->prepare('SELECT id FROM restoration_sites WHERE id=:id AND is_active=1');
        $siteCheck->execute(['id' => $site]);
        if (!$siteCheck->fetchColumn()) {
            throw new RuntimeException('Unknown site', 404);
        }
        if ($kind === 'plantings') {
            $quantity = filter_var($body['number'] ?? null, FILTER_VALIDATE_INT);
            $date = (string) ($body['date'] ?? '');
            $species = trim((string) ($body['species'] ?? ''));
            if ($quantity === false || $quantity <= 0 || $species === '' || strlen($species) > 190) {
                throw new RuntimeException('A positive quantity and valid species are required', 400);
            }
            self::dashboardDate($date, 'date');
            $method = substr(trim((string) ($body['method'] ?? '')), 0, 190);
            Database::transaction(static function (PDO $pdo) use ($id, $site, $quantity, $date, $species, $method): void {
                $find = $pdo->prepare('SELECT batch_id FROM planting_records WHERE id=:id FOR UPDATE');
                $find->execute(['id' => $id]);
                $batchId = $find->fetchColumn();
                if (!$batchId) {
                    throw new RuntimeException('Planting record not found', 404);
                }
                $speciesStmt = $pdo->prepare(
                    'INSERT INTO mangrove_species (name,created_at) VALUES (:name,UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)'
                );
                $speciesStmt->execute(['name' => $species]);
                $speciesId = (int) $pdo->lastInsertId();
                $pdo->prepare(
                    'UPDATE planting_batches SET site_id=:site,species=:species,planted_at=:date WHERE id=:batch'
                )->execute(['site' => $site, 'species' => $species, 'date' => $date, 'batch' => $batchId]);
                $pdo->prepare(
                    'UPDATE planting_records SET site_id=:site,planting_date=:date,species=:species,species_id=:species_id,
                     quantity=:quantity,planting_method=:method WHERE id=:id'
                )->execute([
                    'site' => $site, 'date' => $date, 'species' => $species, 'species_id' => $speciesId,
                    'quantity' => $quantity, 'method' => $method, 'id' => $id,
                ]);
                self::audit($pdo, 'update', 'planting', $id);
            });
        } else {
            $checked = filter_var($body['checked'] ?? null, FILTER_VALIDATE_INT);
            $alive = filter_var($body['alive'] ?? null, FILTER_VALIDATE_INT);
            $dead = filter_var($body['dead'] ?? 0, FILTER_VALIDATE_INT);
            if ($checked === false || $alive === false || $dead === false
                || $checked < 0 || $alive < 0 || $dead < 0 || $alive > $checked || $dead > $checked) {
                throw new RuntimeException('Invalid assessment counts', 400);
            }
            $assessed = isset($body['ts']) ? self::mysqlTimestamp((string) $body['ts']) : gmdate('Y-m-d H:i:s');
            $height = self::optionalNumber($body, 'height_cm', 0, 10000);
            $stmt = Database::connection()->prepare(
                'UPDATE seedling_assessments
                 SET site_id=:site,assessed_at=:assessed,checked_count=:checked,alive_count=:alive,
                     dead_count=:dead,height_cm=:height,notes=:notes WHERE id=:id'
            );
            $stmt->execute([
                'site' => $site, 'assessed' => $assessed, 'checked' => $checked, 'alive' => $alive,
                'dead' => $dead, 'height' => $height, 'notes' => substr((string) ($body['notes'] ?? ''), 0, 4000), 'id' => $id,
            ]);
            if (!$stmt->rowCount()) {
                $exists = Database::connection()->prepare('SELECT id FROM seedling_assessments WHERE id=:id');
                $exists->execute(['id' => $id]);
                if (!$exists->fetchColumn()) {
                    throw new RuntimeException('Condition check not found', 404);
                }
            }
            self::audit(Database::connection(), 'update', 'condition_check', $id);
        }
        Response::json(['ok' => true]);
    }

    private static function createReport(): never
    {
        $body = Request::body();
        $site = trim((string) ($body['site'] ?? ''));
        $type = (string) ($body['type'] ?? '');
        $observations = trim((string) ($body['observations'] ?? ''));
        $types = ['observation', 'mortality', 'flooding', 'environment', 'challenge', 'other'];
        if ($site === '' || !in_array($type, $types, true) || $observations === '' || strlen($observations) > 10000) {
            throw new RuntimeException('A valid site, report type and observation text are required', 400);
        }
        $key = trim((string) ($body['idempotencyKey'] ?? ''));
        if (strlen($key) > 64) {
            throw new RuntimeException('idempotencyKey must not exceed 64 characters', 400);
        }
        $actor = Auth::session();
        $id = self::uuid();
        $stmt = Database::connection()->prepare(
            'INSERT IGNORE INTO field_reports
             (id,site_id,report_type,status,observations,reported_by,idempotency_key,reported_at,created_at)
             SELECT :id,s.id,:type,"open",:observations,:user_id,:idempotency_key,UTC_TIMESTAMP(),UTC_TIMESTAMP()
             FROM restoration_sites s WHERE s.id=:site AND s.is_active=1'
        );
        $stmt->execute([
            'id' => $id, 'type' => $type, 'observations' => $observations,
            'user_id' => $actor['user_id'] ?? null, 'idempotency_key' => $key !== '' ? $key : null,
            'site' => $site,
        ]);
        if (!$stmt->rowCount()) {
            $existing = Database::connection()->prepare('SELECT id FROM field_reports WHERE idempotency_key=:key');
            $existing->execute(['key' => $key]);
            if ($key !== '' && ($existingId = $existing->fetchColumn())) {
                Response::json(['ok' => true, 'id' => $existingId, 'duplicate' => true]);
            }
            $siteCheck = Database::connection()->prepare('SELECT id FROM restoration_sites WHERE id=:site AND is_active=1');
            $siteCheck->execute(['site' => $site]);
            if (!$siteCheck->fetchColumn()) {
                throw new RuntimeException('Unknown site', 404);
            }
            throw new RuntimeException('Report could not be saved', 500);
        }
        self::audit(Database::connection(), 'create', 'field_report', $id);
        Response::json(['ok' => true, 'id' => $id], 201);
    }

    private static function reports(): never
    {
        $sql = 'SELECT id,site_id AS site,report_type AS type,status,observations,reported_at AS ts
                FROM field_reports WHERE 1=1';
        $params = [];
        $site = Request::query('site');
        if ($site !== null && $site !== '') {
            $sql .= ' AND site_id=:site';
            $params['site'] = (string) $site;
        }
        $from = self::dashboardDate(Request::query('from'), 'from');
        $to = self::dashboardDate(Request::query('to'), 'to');
        if ($from && $to && $from > $to) {
            throw new RuntimeException('from must not be after to', 400);
        }
        if ($from) {
            $sql .= ' AND reported_at>=:from_date';
            $params['from_date'] = $from . ' 00:00:00';
        }
        if ($to) {
            $sql .= ' AND reported_at<DATE_ADD(:to_date, INTERVAL 1 DAY)';
            $params['to_date'] = $to . ' 00:00:00';
        }
        $stmt = Database::connection()->prepare($sql . ' ORDER BY reported_at DESC');
        $stmt->execute($params);
        $reports = $stmt->fetchAll();
        foreach ($reports as &$report) {
            $report['ts'] = self::isoTimestamp((string) $report['ts']);
        }
        Response::json($reports);
    }

    private static function updateReportStatus(string $id): never
    {
        $status = (string) (Request::body()['status'] ?? '');
        if (!in_array($status, ['open', 'reviewed', 'resolved'], true)) {
            throw new RuntimeException('status must be open, reviewed or resolved', 400);
        }
        $stmt = Database::connection()->prepare('UPDATE field_reports SET status=:status WHERE id=:id');
        $stmt->execute(['status' => $status, 'id' => $id]);
        if (!$stmt->rowCount()) {
            $exists = Database::connection()->prepare('SELECT id FROM field_reports WHERE id=:id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) {
                throw new RuntimeException('Field report not found', 404);
            }
        }
        self::audit(Database::connection(), 'update_status', 'field_report', $id);
        Response::json(['ok' => true]);
    }

    private static function createAlert(): never
    {
        $body = Request::body();
        $site = trim((string) ($body['site'] ?? ''));
        $message = trim((string) ($body['message'] ?? ''));
        $severityMap = ['red' => 'critical', 'amber' => 'warning', 'info' => 'info', 'warning' => 'warning', 'critical' => 'critical'];
        $severity = $severityMap[(string) ($body['severity'] ?? '')] ?? null;
        if ($site === '' || $message === '' || strlen($message) > 255 || $severity === null) {
            throw new RuntimeException('A valid site, severity and message are required', 400);
        }
        $readingId = null;
        if (array_key_exists('sensor_reading_id', $body) && $body['sensor_reading_id'] !== null && $body['sensor_reading_id'] !== '') {
            $readingId = filter_var($body['sensor_reading_id'], FILTER_VALIDATE_INT);
            if ($readingId === false || $readingId <= 0) {
                throw new RuntimeException('sensor_reading_id must be a positive integer', 400);
            }
        }
        $id = Database::transaction(static function (PDO $pdo) use ($site, $message, $severity, $body, $readingId): int {
            $siteCheck = $pdo->prepare('SELECT id FROM restoration_sites WHERE id=:site AND is_active=1');
            $siteCheck->execute(['site' => $site]);
            if (!$siteCheck->fetchColumn()) {
                throw new RuntimeException('Unknown site', 404);
            }
            if ($readingId !== null) {
                $readingCheck = $pdo->prepare('SELECT id FROM sensor_readings WHERE id=:reading AND site_id=:site');
                $readingCheck->execute(['reading' => $readingId, 'site' => $site]);
                if (!$readingCheck->fetchColumn()) {
                    throw new RuntimeException('Sensor reading does not belong to this site', 400);
                }
            }
            $pdo->prepare(
                'INSERT INTO environmental_alerts
                 (site_id,sensor_reading_id,alert_type,severity,message,status,triggered_at)
                 VALUES (:site,:reading,:type,:severity,:message,"active",UTC_TIMESTAMP())'
            )->execute([
                'site' => $site, 'reading' => $readingId,
                'type' => substr((string) ($body['type'] ?? 'field'), 0, 32),
                'severity' => $severity, 'message' => $message,
            ]);
            $id = (int) $pdo->lastInsertId();
            self::audit($pdo, 'create', 'alert', (string) $id);
            return $id;
        });
        Response::json(['ok' => true, 'id' => $id], 201);
    }

    private static function resolveAlert(string $id): never
    {
        if (!ctype_digit($id)) {
            throw new RuntimeException('Invalid alert ID', 400);
        }
        $stmt = Database::connection()->prepare(
            'UPDATE environmental_alerts SET status="resolved",resolved_at=UTC_TIMESTAMP()
             WHERE id=:id AND status!="resolved"'
        );
        $stmt->execute(['id' => $id]);
        if (!$stmt->rowCount()) {
            $exists = Database::connection()->prepare('SELECT id FROM environmental_alerts WHERE id=:id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) {
                throw new RuntimeException('Alert not found', 404);
            }
        }
        self::audit(Database::connection(), 'resolve', 'alert', $id);
        Response::json(['ok' => true]);
    }

    private static function adminStats(): never
    {
        $pdo = Database::connection();
        $stats = [];
        foreach ([
            'users' => 'SELECT COUNT(*) FROM users WHERE is_active=1',
            'sites' => 'SELECT COUNT(*) FROM restoration_sites WHERE is_active=1',
            'plantings' => 'SELECT COUNT(*) FROM planting_records',
            'conditionChecks' => 'SELECT COUNT(*) FROM seedling_assessments',
            'readings' => 'SELECT COUNT(*) FROM sensor_readings',
            'devices' => 'SELECT COUNT(*) FROM devices',
            'activeAlerts' => 'SELECT COUNT(*) FROM environmental_alerts WHERE status="active"',
            'reports' => 'SELECT COUNT(*) FROM field_reports',
        ] as $key => $query) {
            $stats[$key] = (int) $pdo->query($query)->fetchColumn();
        }
        Response::json($stats);
    }

    private static function users(): never
    {
        $stmt = Database::connection()->query(
            'SELECT u.id,u.name,u.email,u.organization,u.plantation_name,u.plantation_location,
                    r.name AS role,u.is_active,u.created_at
             FROM users u JOIN roles r ON r.id=u.role_id ORDER BY u.created_at DESC'
        );
        Response::json($stmt->fetchAll());
    }

    private static function createUser(): never
    {
        $body = Request::body();
        $name = trim((string) ($body['name'] ?? ''));
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $password = (string) ($body['password'] ?? '');
        $role = (string) ($body['role'] ?? '');
        if ($name === '' || strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($password) < 12 || !in_array($role, ['volunteer', 'guide', 'lead'], true)) {
            throw new RuntimeException('Valid name, email, 12-character password and role are required', 400);
        }
        $pdo = Database::connection();
        $roleStmt = $pdo->prepare('SELECT id FROM roles WHERE name=:name');
        $roleStmt->execute(['name' => $role]);
        $roleId = $roleStmt->fetchColumn();
        if (!$roleId) {
            throw new RuntimeException('Role is not configured', 500);
        }
        $id = self::uuid();
        try {
            $pdo->prepare(
                'INSERT INTO users (id,name,email,password_hash,role_id,is_active,created_at,updated_at)
                 VALUES (:id,:name,:email,:password,:role,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
            )->execute([
                'id' => $id, 'name' => $name, 'email' => $email,
                'password' => password_hash($password, PASSWORD_DEFAULT), 'role' => $roleId,
            ]);
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new RuntimeException('An account with this email already exists', 409);
            }
            throw $exception;
        }
        self::audit($pdo, 'create', 'user', $id);
        Response::json(['ok' => true, 'id' => $id], 201);
    }

    private static function updateUser(string $id): never
    {
        $body = Request::body();
        $role = (string) ($body['role'] ?? '');
        $activeValue = $body['is_active'] ?? null;
        if (!in_array($role, ['volunteer', 'guide', 'lead'], true)
            || !in_array($activeValue, [0, 1, '0', '1', true, false], true)) {
            throw new RuntimeException('A valid role and active status are required', 400);
        }
        $active = filter_var($activeValue, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        $session = Auth::session();
        if (($session['user_id'] ?? null) === $id) {
            throw new RuntimeException('You cannot change your own account access', 409);
        }
        $roleStmt = Database::connection()->prepare('SELECT id FROM roles WHERE name=:role');
        $roleStmt->execute(['role' => $role]);
        $roleId = $roleStmt->fetchColumn();
        if (!$roleId) {
            throw new RuntimeException('Role is not configured', 500);
        }
        Database::transaction(static function (PDO $pdo) use ($id, $roleId, $role, $active): void {
            $target = $pdo->prepare(
                'SELECT u.id,r.name AS role FROM users u JOIN roles r ON r.id=u.role_id
                 WHERE u.id=:id FOR UPDATE'
            );
            $target->execute(['id' => $id]);
            $existing = $target->fetch();
            if (!$existing) {
                throw new RuntimeException('User not found', 404);
            }
            if ($existing['role'] === 'lead' && ($role !== 'lead' || $active !== 1)) {
                $leads = $pdo->query(
                    'SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                     WHERE r.name="lead" AND u.is_active=1 FOR UPDATE'
                )->fetchAll();
                if (count($leads) <= 1) {
                    throw new RuntimeException('At least one active lead account must remain', 409);
                }
            }
            $pdo->prepare(
                'UPDATE users SET role_id=:role,is_active=:active,updated_at=UTC_TIMESTAMP() WHERE id=:id'
            )->execute(['role' => $roleId, 'active' => $active, 'id' => $id]);
            $pdo->prepare(
                'UPDATE sessions SET revoked_at=UTC_TIMESTAMP() WHERE user_id=:id AND revoked_at IS NULL'
            )->execute(['id' => $id]);
            self::audit($pdo, 'update_access', 'user', $id);
        });
        Response::json(['ok' => true]);
    }

    private static function csv(): never
    {
        $pdo = Database::connection();
        $sql = 'SELECT r.id,r.site_id,s.name AS site_name,r.report_type,r.status,r.observations,r.reported_at
                FROM field_reports r JOIN restoration_sites s ON s.id=r.site_id WHERE 1=1';
        $params = [];
        $site = Request::query('site');
        if ($site !== null && $site !== '') {
            $sql .= ' AND r.site_id=:site';
            $params['site'] = (string) $site;
        }
        $from = self::dashboardDate(Request::query('from'), 'from');
        $to = self::dashboardDate(Request::query('to'), 'to');
        if ($from && $to && $from > $to) {
            throw new RuntimeException('from must not be after to', 400);
        }
        if ($from) {
            $sql .= ' AND r.reported_at>=:from_date';
            $params['from_date'] = $from . ' 00:00:00';
        }
        if ($to) {
            $sql .= ' AND r.reported_at<DATE_ADD(:to_date, INTERVAL 1 DAY)';
            $params['to_date'] = $to . ' 00:00:00';
        }
        $stmt = $pdo->prepare($sql . ' ORDER BY r.reported_at DESC');
        $stmt->execute($params);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="mikokonect-field-reports.csv"');
        $output = fopen('php://output', 'wb');
        if ($output === false) {
            throw new RuntimeException('Report export is unavailable', 500);
        }
        fputcsv($output, ['report_id', 'site_id', 'site_name', 'type', 'status', 'observations', 'reported_at']);
        foreach ($stmt->fetchAll() as $row) {
            fputcsv($output, array_values($row));
        }
        fclose($output);
        exit;
    }

    private static function readingValues(array $body): array
    {
        $temperature = self::optionalNumber($body, 'temp_c', -20, 60);
        $level = self::optionalNumber($body, 'level_cm', 0, 1000);
        $salinity = self::optionalNumber($body, 'salinity_index', 0, 100);
        $flood = self::optionalNumber($body, 'flood_min_today', 0, 1440, true);
        $batteryPct = self::optionalNumber($body, 'batt_pct', 0, 100, true);
        $batteryV = self::optionalNumber($body, 'batt_v', 0, 100);
        if ($temperature === null && $level === null && $salinity === null && $flood === null
            && $batteryPct === null && $batteryV === null) {
            throw new RuntimeException('At least one sensor measurement is required', 400);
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

    private static function mysqlTimestamp(mixed $timestamp): string
    {
        if (!is_string($timestamp) || strlen($timestamp) > 64
            || !preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?)?$/', $timestamp)) {
            throw new RuntimeException('Invalid timestamp', 400);
        }
        try {
            $date = new \DateTimeImmutable($timestamp, new \DateTimeZone('UTC'));
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                throw new RuntimeException('Invalid timestamp', 400);
            }
        } catch (\Throwable) {
            throw new RuntimeException('Invalid timestamp', 400);
        }
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function dashboardDate(mixed $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $date = (string) $value;
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new RuntimeException("{$label} must be a valid YYYY-MM-DD date", 400);
        }
        return $date;
    }

    private static function optionalNumber(array $body, string $key, float $minimum, float $maximum, bool $integer = false): int|float|null
    {
        if (!array_key_exists($key, $body) || $body[$key] === null || $body[$key] === '') {
            return null;
        }
        if (!is_numeric($body[$key]) || !is_finite((float) $body[$key])) {
            throw new RuntimeException("{$key} must be a finite number", 400);
        }
        $value = (float) $body[$key];
        if ($value < $minimum || $value > $maximum || ($integer && floor($value) !== $value)) {
            throw new RuntimeException("{$key} is outside the supported range", 400);
        }
        return $integer ? (int) $value : $value;
    }

    private static function isoTimestamp(string $timestamp): string
    {
        return (new \DateTimeImmutable($timestamp, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function audit(PDO $pdo, string $action, string $entityType, string $entityId): void
    {
        $session = Auth::session();
        $pdo->prepare(
            'INSERT INTO audit_logs (user_id,action,entity_type,entity_id,ip_address,created_at)
             VALUES (:user_id,:action,:entity_type,:entity_id,:ip,UTC_TIMESTAMP())'
        )->execute([
            'user_id' => $session['user_id'] ?? null,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => substr($entityId, 0, 64),
            'ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
        ]);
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
