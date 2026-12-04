<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrLanguageClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

final class ServarrLanguageClientTest extends TestCase
{
    public function testEveryNamedLanguageIsListedByIdIncludingOriginalAndUnknown(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response(
            '[{"id":-2,"name":"Original"},{"id":0,"name":"Unknown"},{"id":1,"name":"English"},{"id":8,"name":" Japanese "},{"id":9,"name":""},{"name":"No id"}]',
        )]);
        $client = new ServarrLanguageClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());

        $listed = $client->listLanguageNames(self::context());

        self::assertTrue($listed->isSuccess());
        self::assertSame([-2 => 'Original', 0 => 'Unknown', 1 => 'English', 8 => 'Japanese'], $listed->getValue());
        self::assertSame('https://fixture.invalid/api/v3/language', $fixture->requests[0][1]);
    }

    public function testALanguageListTheAppDoesNotAnswerIsADependencyFailure(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 0, 'Connection refused')]);
        $tracker = new ServarrFetchFailureTracker();
        $client = new ServarrLanguageClient($fixture->logger, $fixture->http, $tracker);

        $listed = $client->listLanguageNames(self::context());

        self::assertTrue($listed->isFailure());
        self::assertStringContainsString('did not answer its languages', $listed->getMessage());
        self::assertSame(1, $tracker->count());
    }

    private static function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '', 'https://fixture.invalid', 'key');
    }
}
