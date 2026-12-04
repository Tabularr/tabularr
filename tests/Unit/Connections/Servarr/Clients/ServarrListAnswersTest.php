<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrHistoryClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A list read that gets a JSON object with a 200 fails like a request that got no answer. A proxy
 * or an error page answers so, and an empty list read from it would empty what the list holds.
 */
final class ServarrListAnswersTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function answers(): iterable
    {
        yield 'an error object' => ['{"message":"Unauthorized"}', false];
        yield 'an empty object' => ['{}', false];
        yield 'an object of objects' => ['{"a":{"id":1,"label":"x"}}', false];
        yield 'an empty list' => ['[]', true];
        yield 'a list after white space' => ["\n [{\"id\":1,\"label\":\"x\",\"seriesIds\":[]}]", true];
    }

    #[DataProvider('answers')]
    public function testATagDetailAnswerIsAListOrAFailure(string $body, bool $read): void
    {
        $tracker = new ServarrFetchFailureTracker();
        $detail = (new ServarrTagClient(self::createStub(LoggerInterface::class), self::answering($body), $tracker))->getTagDetail(self::context());

        self::assertSame([$read, $read ? 0 : 1], [$detail->isSuccess(), $tracker->count()]);
    }

    #[DataProvider('answers')]
    public function testAHistoryAnswerIsAListOrAFailure(string $body, bool $read): void
    {
        $tracker = new ServarrFetchFailureTracker();
        $history = (new ServarrHistoryClient(self::createStub(LoggerInterface::class), self::answering($body), $tracker))->eachSince(self::context(), 0, static function (): void {});

        self::assertSame($read, $history->isSuccess());
    }

    private static function answering(string $body): HttpClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => true, 'status' => 200, 'body' => $body, 'error' => null]);
        $http->method('getToStream')->willReturnCallback(static function (string $url, $sink) use ($body): array {
            if (is_resource($sink)) {
                fwrite($sink, $body);
            }

            return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null];
        });

        return $http;
    }

    private static function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '', 'http://sonarr', 'key', 1, 'Sonarr');
    }
}
