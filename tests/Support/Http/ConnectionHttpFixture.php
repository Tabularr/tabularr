<?php

declare(strict_types=1);

namespace Tests\Support\Http;

use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use PHPUnit\Framework\MockObject\Stub;
use Tests\Support\Logging\SpyLogger;
use Throwable;

/**
 * Captures client requests and diagnostics without opening a network connection.
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ConnectionHttpFixture
{
    public const string SECRET = 'wo42-private-api-key';

    /** @var list<array<mixed>> */
    public array $requests = [];

    public readonly SpyLogger $logger;

    /** @param list<HttpResponse>|Throwable $responses */
    public function __construct(public readonly HttpClient&Stub $http, array|Throwable $responses)
    {
        $this->logger = new SpyLogger();
        foreach (['get', 'post', 'put', 'request'] as $method) {
            if ($responses instanceof Throwable) {
                $http->method($method)->willThrowException($responses);
                continue;
            }
            $http->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method, $responses): array {
                $this->requests[] = [$method, ...$arguments];
                $response = $responses[min(count($this->requests) - 1, count($responses) - 1)];

                return $response;
            });
        }
    }

    /** @return HttpResponse */
    public static function response(string $body = '[]', int $status = 200, ?string $error = null): array
    {
        return ['ok' => $status >= 200 && $status < 300 && $error === null,
            'status' => $status, 'body' => $body, 'error' => $error, 'errno' => $status === 0 ? ($error === 'Operation timed out' ? 28 : 7) : 0, 'content_type' => 'application/json'];
    }

    /** @return array<array-key, array{HttpResponse}> */
    public static function failures(): array
    {
        return [
            'timeout' => [self::response('', 0, 'Operation timed out')],
            'refused connection' => [self::response('', 0, 'Connection refused')],
            '401' => [self::response('{"message":"Unauthorized"}', 401)],
            '403' => [self::response('{"message":"Forbidden"}', 403)],
            '404' => [self::response('{"message":"Not found"}', 404)],
            '500' => [self::response('{"message":"Internal error"}', 500)],
            'HTML' => [self::response('<html>Bad gateway</html>')],
            'scalar' => [self::response('null')],
        ];
    }

    /**
     * @param Result<mixed> $result
     * @return array<mixed>
     */
    public static function result(Result $result): array
    {
        return [$result->isSuccess(), $result->getSubtype()?->value, $result->getMessage(),
            $result->getCategory(), $result->getLogLevel()->value, $result->isSuccess() ? $result->getValue() : null];
    }

    /** @return list<string> */
    public function diagnostics(): array
    {
        $messages = [];
        foreach ($this->logger->entries as $entry) {
            $messages[] = is_array($entry['message']) ? implode("\n", $entry['message']) : $entry['message'];
        }
        foreach ($this->logger->throwables as $throwable) {
            $messages[] = $throwable->getMessage();
        }

        return $messages;
    }
}
