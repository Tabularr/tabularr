<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrQualityDefinitionClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** Pins the quality catalog's list and identifier validation. */
final class ServarrQualityDefinitionClientTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function invalidBodies(): iterable
    {
        foreach (['[]', '{}', '{"quality":{"id":1,"name":"HD"}}', '[null]', '[{}]', '[{"quality":1}]',
            '[{"quality":{"id":"1","name":"HD"}}]', '[{"quality":{"id":-1,"name":"HD"}}]',
            '[{"quality":{"id":1,"name":1}}]', '[{"quality":{"id":1,"name":""}}]'] as $body) {
            yield $body => [$body];
        }
    }

    #[DataProvider('invalidBodies')]
    public function testMalformedCatalogsReturnCommandFailures(string $body): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($body)]);
        $client = new ServarrQualityDefinitionClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        self::assertTrue($client->choices(new ServarrContext($meta, '/media', 'https://fixture.invalid', 'key'))->isCommandFailure());
    }
}
