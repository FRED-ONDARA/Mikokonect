<?php

declare(strict_types=1);

namespace Mikokonect;

final class Request
{
    public static function body(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === '' || $raw === false) {
            return $_POST;
        }
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            throw new \RuntimeException('Invalid JSON request body', 400);
        }
        return $body;
    }

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function path(): string
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $path = preg_replace('#/api(?:/index\.php)?#', '', $path, 1) ?: '/';
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        $path = rtrim($path, '/');
        return $path === '' ? '/' : $path;
    }

    public static function query(string $key, mixed $default = null): mixed
    {
        return $_GET[$key] ?? $default;
    }
}
