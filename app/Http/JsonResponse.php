<?php

declare(strict_types=1);

namespace App\Http;

final class JsonResponse
{
    /** @param array<string, mixed> $payload @param array<string, string> $headers */
    public static function send(array $payload, int $status = 200, array $headers = []): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Referrer-Policy: no-referrer');
            header('Cache-Control: no-store, max-age=0');
            header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

            foreach ($headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
        }

        echo json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        exit;
    }

    /**
     * @param array<string, mixed>  $extra
     * @param array<string, string> $headers
     */
    public static function error(
        string $message,
        int $status,
        string $code = 'error',
        array $extra = [],
        array $headers = [],
    ): never {
        self::send(['status' => 'error', 'code' => $code, 'message' => $message] + $extra, $status, $headers);
    }
}
