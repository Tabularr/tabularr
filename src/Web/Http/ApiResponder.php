<?php

declare(strict_types=1);

namespace App\Web\Http;

class ApiResponder
{
    /** @param array<int|string, mixed> $data */
    public static function ok(array $data = [], int $statusCode = 200): Response
    {
        return Response::json([
            'ok'    => true,
            'data'  => $data,
            'error' => null,
        ], $statusCode);
    }

    /** @param array<string, mixed> $meta */
    public static function error(string $message, int $statusCode = 400, string $code = 'bad_request', array $meta = []): Response
    {
        return Response::json([
            'ok'    => false,
            'error' => [
                'code'    => $code,
                'message' => $message,
                'meta'    => $meta,
            ],
        ], $statusCode);
    }
}
