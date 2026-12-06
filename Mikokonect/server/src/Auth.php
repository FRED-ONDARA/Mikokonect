<?php

declare(strict_types=1);

namespace Mikokonect;

use PDO;
use RuntimeException;

final class Auth
{
    private const RANK = ['guide' => 1, 'volunteer' => 2, 'lead' => 3];

    public static function login(): array
    {
        $body = Request::body();
        $pin = trim((string) ($body['pin'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $selectedRole = trim((string) ($body['role'] ?? ''));
        $pdo = Database::connection();

        $role = null;
        $member = null;

        if ($password !== '' && $email !== '') {
            $stmt = $pdo->prepare('SELECT u.*, r.name AS role_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.email=:email AND u.is_active=1');
            $stmt->execute(['email' => $email]);
            $row = $stmt->fetch();
            if ($row && !empty($row['password_hash']) && password_verify($password, (string) $row['password_hash'])) {
                $role = $row['role_name'];
                $member = self::memberPayload($row);
            }
        }

        if ($role === null && $pin !== '') {
            $environment = getenv('APP_ENV') ?: 'development';
            $pins = [
                'volunteer' => getenv('VOLUNTEER_PIN') ?: ($environment === 'production' ? '' : '1111'),
                'lead' => getenv('LEAD_PIN') ?: ($environment === 'production' ? '' : '2222'),
                'guide' => getenv('GUIDE_PIN') ?: ($environment === 'production' ? '' : '3333'),
            ];
            foreach ($pins as $candidateRole => $candidatePin) {
                if ($candidatePin !== '' && hash_equals((string) $candidatePin, $pin) && ($selectedRole === '' || $selectedRole === $candidateRole)) {
                    $role = $candidateRole;
                    break;
                }
            }
        }

        if ($role === null) {
            throw new RuntimeException('Wrong PIN or password', 401);
        }

        $token = bin2hex(random_bytes(32));
        $expires = (new \DateTimeImmutable('+12 hours', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO sessions (token_hash,user_id,role_name,expires_at,created_at) VALUES (:hash,:user_id,:role,:expires,UTC_TIMESTAMP())')
            ->execute(['hash' => hash('sha256', $token), 'user_id' => $member['id'] ?? null, 'role' => $role, 'expires' => $expires]);

        return ['token' => $token, 'role' => $role, 'member' => $member];
    }

    public static function requireRole(string $minimum): array
    {
        $role = self::bearerRole();
        if ($role === null) {
            throw new RuntimeException('Authentication required', 401);
        }
        if ((self::RANK[$role] ?? 0) < (self::RANK[$minimum] ?? 99)) {
            throw new RuntimeException('Not allowed for your role', 403);
        }
        $session = self::session();
        return ['role' => $role, 'user_id' => $session['user_id'] ?? null];
    }

    public static function bearerRole(): ?string
    {
        $session = self::session();
        return $session ? (string) $session['role_name'] : null;
    }

    public static function session(): ?array
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
            $token = trim($matches[1]);
        } else {
            $token = '';
        }
        if ($token === '') {
            return null;
        }
        $stmt = Database::connection()->prepare(
            'SELECT s.role_name,s.user_id FROM sessions s
             LEFT JOIN users u ON u.id=s.user_id
             LEFT JOIN roles r ON r.id=u.role_id
             WHERE s.token_hash=:hash
               AND s.expires_at > UTC_TIMESTAMP()
               AND s.revoked_at IS NULL
               AND (s.user_id IS NULL OR (u.is_active=1 AND r.name=s.role_name))'
        );
        $stmt->execute(['hash' => hash('sha256', $token)]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function deviceRole(): bool
    {
        return self::deviceIdentity() !== null;
    }

    public static function deviceIdentity(): ?array
    {
        $provided = (string) ($_SERVER['HTTP_X_DEVICE_KEY'] ?? '');
        if ($provided === '') {
            return null;
        }
        $expected = (string) (getenv('DEVICE_KEY') ?: '');
        $stmt = Database::connection()->prepare(
            'SELECT d.id,d.site_id FROM device_credentials c
             JOIN devices d ON d.id=c.device_id
             WHERE c.credential_hash=:hash AND c.is_active=1 AND d.status!="disabled"
               AND (c.expires_at IS NULL OR c.expires_at>UTC_TIMESTAMP())'
        );
        $stmt->execute(['hash' => hash('sha256', $provided)]);
        $device = $stmt->fetch();
        if ($device) {
            return ['id' => (string) $device['id'], 'site_id' => (string) $device['site_id']];
        }
        if ($expected !== '' && hash_equals($expected, $provided)) {
            return ['id' => null, 'site_id' => null];
        }
        return null;
    }

    private static function memberPayload(array $row): array
    {
        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'email' => $row['email'],
            'organization' => $row['organization'],
            'role' => $row['role_name'],
        ];
    }
}
