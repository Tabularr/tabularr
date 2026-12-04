<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tvdb;

use App\Core\Http\HttpClient;
use App\Core\Utils\Json;

/**
 * TheTVDB answers a unit test scripts: a JSON body with a status and headers, and the login,
 * refusal and timeout shapes TheTVDB's API sends.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class TvdbAnswers
{
    /**
     * @param array<array-key, mixed> $body
     * @param array<string, string> $headers
     * @return HttpResponse
     */
    public static function json(int $status, array $body, array $headers = []): array
    {
        return [
            'ok' => $status < 400, 'status' => $status, 'body' => (string) Json::encodeValue($body), 'error' => null, 'errno' => 0,
            'content_type' => 'application/json', 'headers' => $headers + ['content-type' => 'application/json'],
        ];
    }

    /** @return HttpResponse */
    public static function login(string $token = 'token-1'): array
    {
        return self::json(200, ['status' => 'success', 'data' => ['token' => $token]]);
    }

    /** @return HttpResponse */
    public static function unauthorized(): array
    {
        return self::json(401, ['status' => 'failure', 'message' => 'Unauthorized', 'data' => null]);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param array<string, mixed>|null $links
     * @return HttpResponse
     */
    public static function ok(array $data, ?array $links = null): array
    {
        return self::json(200, ['status' => 'success', 'data' => $data] + ($links === null ? [] : ['links' => $links]));
    }

    /** @return HttpResponse */
    public static function timeout(): array
    {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Operation timed out', 'errno' => 28, 'content_type' => ''];
    }
}
