<?php

declare(strict_types=1);

$envFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env.php';
if (is_file($envFile)) {
    $env = require $envFile;
    foreach ($env as $key => $value) {
        if (!array_key_exists($key, $_ENV)) {
            $_ENV[$key] = (string) $value;
        }
    }
}

const DB_CHARSET = 'utf8mb4';
