<?php

declare(strict_types=1);

$envFile = dirname(__DIR__) . '/.env.php';
if (!is_file($envFile)) {
    fwrite(STDERR, "Missing server/.env.php. Copy .env.php.example to .env.php and configure MySQL.\n");
    exit(1);
}

$env = require $envFile;
$host = $env['DB_HOST'] ?? '127.0.0.1';
$port = $env['DB_PORT'] ?? '3306';
$database = $env['DB_NAME'] ?? 'mikokonect';
$user = $env['DB_USER'] ?? 'root';
$password = $env['DB_PASS'] ?? '';

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};charset=utf8mb4",
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '``', $database)
        . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo->exec('USE `' . str_replace('`', '``', $database) . '`');

    $files = [
        dirname(__DIR__, 2) . '/database/migrations/001_create_mikokonect_schema.sql',
        dirname(__DIR__, 2) . '/database/migrations/002_add_reading_firmware_metadata.sql',
        dirname(__DIR__, 2) . '/database/seeds/001_seed_roles_and_sensors.sql',
    ];
    foreach ($files as $file) {
        $sql = (string) file_get_contents($file);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $pdo->exec($statement);
        }
        echo "Applied " . basename($file) . "\n";
    }
    echo "Database ready: {$database}\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
