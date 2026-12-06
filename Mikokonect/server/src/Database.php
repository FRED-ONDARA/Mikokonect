<?php

declare(strict_types=1);

namespace Mikokonect;

use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    private static ?PDO $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $host = self::requiredEnvironment('DB_HOST');
        $port = self::requiredEnvironment('DB_PORT');
        $name = self::requiredEnvironment('DB_NAME');
        $user = self::requiredEnvironment('DB_USER');
        $pass = self::databasePassword();

        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=" . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        $sslCa = getenv('DB_SSL_CA');
        if ($sslCa === false || $sslCa === '') {
            if ((getenv('APP_ENV') ?: 'development') === 'production') {
                throw new RuntimeException('DB_SSL_CA is required in production', 503);
            }
        } else {
            if (!is_file($sslCa) || !is_readable($sslCa)) {
                throw new RuntimeException('DB_SSL_CA must point to a readable CA certificate', 503);
            }
            $options[PDO::MYSQL_ATTR_SSL_CA] = $sslCa;
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }

        try {
            self::$pdo = new PDO($dsn, $user, $pass, $options);
            self::$pdo->exec("SET time_zone = '+00:00'");
        } catch (PDOException $exception) {
            error_log('Mikokonect MySQL connection failed: ' . $exception->getMessage());
            throw new RuntimeException('Database connection unavailable', 503);
        }

        return self::$pdo;
    }

    public static function transaction(callable $operation): mixed
    {
        $pdo = self::connection();
        $pdo->beginTransaction();
        try {
            $result = $operation($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function requiredEnvironment(string $key): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            throw new RuntimeException("Required environment variable {$key} is missing", 503);
        }
        return $value;
    }

    private static function databasePassword(): string
    {
        $value = getenv('DB_PASSWORD');
        if ($value === false || $value === '') {
            if ((getenv('APP_ENV') ?: 'development') === 'production') {
                throw new RuntimeException('DB_PASSWORD is required in production', 503);
            }
            return '';
        }
        return $value;
    }
}
