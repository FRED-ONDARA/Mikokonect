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
            if ($row && password_verify($password, (string) $row['password_hash'])) {
                $role = $row['role_name'];
                $member = self::memberPayload($row);
            }
        }

        if ($role === null && $pin !== '') {
            $pins = [
                'volunteer' => $_ENV['VOLUNTEER_PIN'] ?? '1111',
                'lead' => $_ENV['LEAD_PIN'] ?? '2222',
                'guide' => $_ENV['GUIDE_PIN'] ?? '3333',
            ];
            foreach ($pins as $candidateRole => $candidatePin) {
                if (hash_equals((string) $candidatePin, $pin) && ($selectedRole === '' || $selectedRole === $candidateRole)) {
                    $role = $candidateRole;
                    break;
                }
            }
        }

        if ($role === null) {
            throw new RuntimeException('Wrong PIN or password', 401);
        }

        $token = bin2hex(random_bytes(32));
        $expires = (new \DateTimeImmutable('+12 hours'))->format('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO sessions (token_hash,role_name,expires_at,created_at) VALUES (:hash,:role,:expires,UTC_TIMESTAMP())')
            ->execute(['hash' => hash('sha256', $token), 'role' => $role, 'expires' => $expires]);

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
        return ['role' => $role];
    }

    public static function bearerRole(): ?string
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
            'SELECT role_name FROM sessions
             WHERE token_hash=:hash
               AND expires_at > UTC_TIMESTAMP()
               AND revoked_at IS NULL'
        );
        $stmt->execute(['hash' => hash('sha256', $token)]);
        $row = $stmt->fetch();
        return $row ? (string) $row['role_name'] : null;
    }

    public static function deviceRole(): bool
    {
        $provided = $_SERVER['HTTP_X_DEVICE_KEY'] ?? '';
        $expected = (string) ($_ENV['DEVICE_KEY'] ?? '');
        if ($expected !== '' && hash_equals($expected, $provided)) {
            return true;
        }
        if ($provided === '') {
            return false;
        }
        $stmt = Database::connection()->prepare(
            'SELECT id FROM devices WHERE credential_hash=:hash AND status!="disabled"'
        );
        $stmt->execute(['hash' => hash('sha256', $provided)]);
        return (bool) $stmt->fetchColumn();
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
