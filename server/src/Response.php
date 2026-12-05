<?php

declare(strict_types=1);

namespace Mikokonect;

final class Response
{
    public static function json(mixed $data = null, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function error(string $message, int $status = 400, array $details = []): never
    {
        $body = ['error' => $message];
        if ($details) {
            $body['details'] = $details;
        }
        self::json($body, $status);
    }
}
