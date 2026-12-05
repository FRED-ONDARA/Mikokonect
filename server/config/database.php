<?php

declare(strict_types=1);

/**
 * Returns a shared PDO connection.
 *
 * This file does not connect to MySQL when it is included.
 * Connection occurs only when mikokonect_pdo() is first called.
 */

function mikokonect_environment(string $key, mixed $default = null): mixed
{
    $envFile = __DIR__ . '/../.env.php';
    if (is_file($envFile)) {
        static $values = null;
        if ($values === null) {
            $loaded = require $envFile;
            $values = is_array($loaded) ? $loaded : [];
        }
        if (array_key_exists($key, $values)) {
            return $values[$key];
        }
    }

    $value = getenv($key);
    return $value !== false ? $value : $default;
}

function mikokonect_pdo(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = (string) mikokonect_environment('DB_HOST', '127.0.0.1');
    $port = (string) mikokonect_environment('DB_PORT', '3306');
    $database = (string) mikokonect_environment('DB_NAME', 'mikokonect');
    $username = (string) mikokonect_environment('DB_USER', 'root');
    $password = (string) mikokonect_environment('DB_PASS', '');

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $host,
        $port,
        $database
    );

    try {
        $pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    } catch (PDOException $exception) {
        error_log('MIKOKONECT database connection failed: ' . $exception->getMessage());
        throw new RuntimeException('Database connection unavailable', 503);
    }
}
