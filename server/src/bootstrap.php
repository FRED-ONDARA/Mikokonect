<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/app.php';

if (($_ENV['APP_ENV'] ?? 'development') !== 'production') {
    ini_set('display_errors', '0');
    error_reporting(E_ALL);
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Mikokonect\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});
