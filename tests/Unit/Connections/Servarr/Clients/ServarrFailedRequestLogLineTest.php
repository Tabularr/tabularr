<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrHistoryClient;
use App\Connections\Servarr\Clients\ServarrNamingConfigClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * One failed request to Sonarr, Radarr, or Lidarr writes one line a person sees on the Events
 * page, which says why in the sentence every connection uses and keeps the method, the address,
 * and the transfer library's words after it. The Result the client returns for the same request
 * is logged by its caller, and that log is a debug line, so the Events page shows one row for the
 * request beside the task's own row rather than two.
 */
final class ServarrFailedRequestLogLineTest extends TestCase
{
    private const string REFUSED = 'Failed to connect to 127.0.0.1 port 7878 after 2041 ms: Could not connect to server';

    /** @return array<string, array{\Closure(HttpClient, SpyLogger, ServarrContext): Result<mixed>, string}> */
    public static function reads(): array
    {
        return [
            'history' => [
                static fn(HttpClient $http, SpyLogger $logger, ServarrContext $context): Result => (new ServarrHistoryClient($logger, $http, new ServarrFetchFailureTracker()))
                    ->eachSince($context, 1795245000, static function (): void {}),
                'GET http://127.0.0.1:7878/api/v3/history/since?date=2026-11-21T07%3A10%3A00Z',
            ],
            'naming config' => [
                static fn(HttpClient $http, SpyLogger $logger, ServarrContext $context): Result => (new ServarrNamingConfigClient($logger, $http, new ServarrFetchFailureTracker()))
                    ->fetch($context),
                'GET http://127.0.0.1:7878/api/v3/config/naming',
            ],
            'tag detail' => [
                static fn(HttpClient $http, SpyLogger $logger, ServarrContext $context): Result => (new ServarrTagClient($logger, $http, new ServarrFetchFailureTracker()))
                    ->getTagDetail($context),
                'GET http://127.0.0.1:7878/api/v3/tag/detail',
            ],
        ];
    }

    /** @param \Closure(HttpClient, SpyLogger, ServarrContext): Result<mixed> $read */
    #[DataProvider('reads')]
    public function testAFailedRequestWritesOneLineAPersonSees(\Closure $read, string $request): void
    {
        $asked = [];
        $refused = ['ok' => false, 'status' => 0, 'body' => '', 'error' => self::REFUSED, 'errno' => CURLE_COULDNT_CONNECT, 'content_type' => '', 'connected' => false];
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(static function (string $url, array $headers = [], array $options = []) use (&$asked, $refused): array {
            $asked[] = $options;

            return $refused;
        });
        $http->method('getToStream')->willReturnCallback(static function (string $url, $sink, array $headers = [], array $options = []) use (&$asked, $refused): array {
            $asked[] = $options;

            return $refused;
        });
        $logger = new SpyLogger();
        $context = new ServarrContext(ServarrTypeMeta::forType('radarr') ?? self::fail('Radarr is a Servarr type.'), '', 'http://127.0.0.1:7878', 'a-key', connectionName: 'Radarr');

        $result = $read($http, $logger, $context);
        (new ResultHandler($logger))->log($result, __METHOD__);

        self::assertTrue($result->isFailure());
        self::assertSame(
            ['Radarr did not answer at 127.0.0.1:7878; nothing is accepting connections there. ' . $request . ': ' . self::REFUSED],
            [...$logger->messagesAt(LogLevel::Warning), ...$logger->messagesAt(LogLevel::Error)],
        );
        self::assertSame([], $logger->messagesAt(LogLevel::Notice));
        self::assertSame([false], array_map(static fn(array $options): mixed => $options['log_failure'] ?? true, $asked), 'The HTTP client writes no line of its own for the request.');
    }
}
