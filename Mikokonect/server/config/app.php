<?php

declare(strict_types=1);

$environmentNames = [
    'APP_ENV',
    'DB_HOST',
    'DB_PORT',
    'DB_NAME',
    'DB_USER',
    'DB_PASSWORD',
    'DB_SSL_CA',
    'DEVICE_KEY',
    'VOLUNTEER_PIN',
    'LEAD_PIN',
    'GUIDE_PIN',
];
$localEnvironmentFile = dirname(__DIR__) . '/.env';

if (is_file($localEnvironmentFile)) {
    $localValues = parse_ini_file($localEnvironmentFile, false, INI_SCANNER_RAW);
    if ($localValues === false) {
        throw new RuntimeException('Unable to parse server/.env');
    }

    $environment = getenv('APP_ENV');
    if ($environment === false) {
        $environment = (string) ($localValues['APP_ENV'] ?? 'development');
    }
    if (strtolower($environment) !== 'production') {
        foreach ($localValues as $name => $value) {
            if (in_array($name, $environmentNames, true) && getenv($name) === false) {
                putenv($name . '=' . (string) $value);
            }
        }
    }
}

foreach ($environmentNames as $name) {
    $value = getenv($name);
    if ($value !== false) {
        $_ENV[$name] = $value;
    }
}

const DB_CHARSET = 'utf8mb4';
