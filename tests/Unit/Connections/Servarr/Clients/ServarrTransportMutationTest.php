<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrCommandClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\ServarrClientProbe;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Logging\SpyLogger;

/** Pins batch authentication and bounded write diagnostics through fake HTTP. */
final class ServarrTransportMutationTest extends TestCase
{
    public function testBatchDefaultsCountFailuresAndSendTheApiKey(): void
    {
        $http = $this->createMock(HttpClient::class);
        $urls = [3 => 'https://fixture.invalid/one', 9 => 'https://fixture.invalid/two'];
        $http->expects(self::once())->method('getConcurrent')->with($urls, ['X-Api-Key: fixture-key'])
            ->willReturn([3 => Fixture::response('', 503), 9 => Fixture::response('[{"id":9}]')]);
        $tracker = new ServarrFetchFailureTracker();
        $client = new ServarrClientProbe(new SpyLogger(), $http, $tracker);
        self::assertSame([3 => null, 9 => [['id' => 9]]], $client->fetchBatch(self::context(), $urls));
        self::assertSame(1, $tracker->count());
    }

    public function testBatchErrorDiagnosticsRedactTheApiKey(): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('getConcurrent')->willReturn([1 => Fixture::response('', 0, 'fixture-key')]);
        $logger = new SpyLogger();
        $client = new ServarrClientProbe($logger, $http, new ServarrFetchFailureTracker());
        self::assertSame([1 => null], $client->fetchBatch(self::context(), [1 => 'https://fixture.invalid/one']));
        self::assertStringNotContainsString('fixture-key', implode('\n', $logger->messagesAt(LogLevel::Error)));
    }

    public function testWhitespaceWriteResponseIsAnEmptyBody(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response(" \n\t ")]);
        $client = new ServarrCommandClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        self::assertTrue($client->send(self::context(), ['name' => 'RescanSeries'])->isUnexpectedValueFailure());
        self::assertSame([], $fixture->logger->messagesAt(LogLevel::Error));
    }

    public function testWriteRefusalKeepsThreeHundredCharactersOfTheFirstTrimmedLine(): void
    {
        $detail = str_repeat('é', 302);
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response("  " . $detail . "\nsecond line  ", 503)]);
        $client = new ServarrCommandClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $result = $client->send(self::context(), ['name' => 'RescanSeries']);
        self::assertTrue($result->isCommandFailure());
        self::assertSame('Sonarr at fixture.invalid answered with an error of its own. POST https://fixture.invalid/api/v3/command: HTTP 503 ' . str_repeat('é', 300), $result->getMessage());
    }

    private static function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        return new ServarrContext($meta, '/media', 'https://fixture.invalid', 'fixture-key');
    }
}
