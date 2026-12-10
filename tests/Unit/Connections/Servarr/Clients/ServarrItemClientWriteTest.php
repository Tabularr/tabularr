<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Models\ServarrValidationError;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** Covers {@see ServarrItemClient::fetchItem()} and {@see ServarrItemClient::putItem()}. */
final class ServarrItemClientWriteTest extends TestCase
{
    public function testFetchItemSkipsTheCacheAndRefreshesIt(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"id":5,"monitored":true}'),
            Fixture::response('{"id":5,"monitored":false}'),
        ]);
        $client = new ServarrItemClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());

        self::assertSame(['id' => 5, 'monitored' => true], $client->getItem(self::context(), 5));
        $fresh = $client->fetchItem(self::context(), 5);

        self::assertTrue($fresh->isSuccess());
        self::assertSame(['id' => 5, 'monitored' => false], $fresh->getValue());
        self::assertSame(['id' => 5, 'monitored' => false], $client->getItem(self::context(), 5));
        self::assertCount(2, $fixture->requests);
    }

    public function testFetchItemFailsWhenTheAppDoesNotAnswerARecord(): void
    {
        $answers = [
            'Sonarr Main did not answer at fixture.invalid; nothing is accepting connections there.' => Fixture::response('', 0, 'Connection refused'),
            'Sonarr Main did not answer series 5' => Fixture::response('[]'),
        ];
        foreach ($answers as $said => $response) {
            $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);
            $client = new ServarrItemClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());

            $fetched = $client->fetchItem(self::context(), 5);

            self::assertTrue($fetched->isFailure());
            self::assertStringContainsString($said, $fetched->getMessage());
        }
    }

    public function testAnAcceptedPutCarriesTheAnsweredRecordAndDropsTheCachedOne(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"id":5,"seasonFolder":true}'),
            Fixture::response('{"id":5,"seasonFolder":false}', 202),
            Fixture::response('{"id":5,"seasonFolder":false}'),
        ]);
        $client = new ServarrItemClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $client->getItem(self::context(), 5);

        $put = $client->putItem(self::context(), 5, ['id' => 5, 'seasonFolder' => false]);

        self::assertTrue($put->isSuccess());
        self::assertTrue($put->getValue()->isAccepted());
        self::assertSame(['id' => 5, 'seasonFolder' => false], $put->getValue()->record);
        self::assertSame(['put', 'https://fixture.invalid/api/v3/series/5?moveFiles=false', ['X-Api-Key: ' . Fixture::SECRET], ['id' => 5, 'seasonFolder' => false], ['log_failure' => false]], $fixture->requests[1]);
        $client->getItem(self::context(), 5);
        self::assertCount(3, $fixture->requests);
    }

    public function testMoveFilesIsSentWhenAsked(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{}', 202)]);
        $client = new ServarrItemClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());

        self::assertTrue($client->putItem(self::context('radarr'), 2, ['id' => 2], true)->isSuccess());
        self::assertSame('https://fixture.invalid/api/v3/movie/2?moveFiles=true', $fixture->requests[0][1]);
    }

    public function testAV5WriteDropsTheSameItemCacheAsAV3Write(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"id":5,"seasonType":"official"}'),
            Fixture::response('{"id":5,"seasonType":"dvd"}', 202),
            Fixture::response('{"id":5,"seasonType":"dvd"}'),
        ]);
        $client = new ServarrItemClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $client->getItem(self::context(), 5);

        $put = $client->putItem(self::context(), 5, ['id' => 5, 'seasonType' => 'dvd'], apiVersion: 'v5');

        self::assertTrue($put->isSuccess());
        self::assertTrue($put->getValue()->isAccepted());
        self::assertSame('dvd', $put->getValue()->record['seasonType']);
        self::assertSame('https://fixture.invalid/api/v5/series/5?moveFiles=false', $fixture->requests[1][1]);
        self::assertSame(['id' => 5, 'seasonType' => 'dvd'], $client->getItem(self::context(), 5));
        self::assertCount(3, $fixture->requests);
        self::assertSame('https://fixture.invalid/api/v3/series/5', $fixture->requests[2][1]);
    }

    public function testABadRequestIsARejectedWriteWithTheFieldsItNamed(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response(
            '[{"propertyName":"QualityProfileId","errorMessage":"Quality Profile does not exist"}]',
            400,
        )]);
        $client = new ServarrItemClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());

        $put = $client->putItem(self::context(), 5, ['id' => 5, 'qualityProfileId' => 99999]);

        self::assertTrue($put->isSuccess());
        self::assertSame(LogLevel::Notice, $put->getLogLevel());
        $write = $put->getValue();
        self::assertFalse($write->isAccepted());
        self::assertEquals([new ServarrValidationError('qualityProfileId', 'Quality Profile does not exist')], $write->errors);
        self::assertNotSame('', $write->refusal);
    }

    public function testAnotherErrorStatusOrNoAnswerIsACommandFailureWithoutTheKey(): void
    {
        foreach ([Fixture::response('{"message":"Internal error"}', 500), Fixture::response('', 0, 'Connection refused')] as $response) {
            $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);
            $tracker = new ServarrFetchFailureTracker();
            $client = new ServarrItemClient($fixture->logger, $fixture->http, $tracker);

            $put = $client->putItem(self::context(), 5, ['id' => 5]);

            self::assertTrue($put->isCommandFailure());
            self::assertStringContainsString('PUT https://fixture.invalid/api/v3/series/5?moveFiles=false', $put->getMessage());
            self::assertStringNotContainsString(Fixture::SECRET, $put->getMessage());
            self::assertSame(1, $tracker->count());
        }
    }

    private static function context(string $type = 'sonarr'): ServarrContext
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);

        return new ServarrContext($meta, '', 'https://fixture.invalid', Fixture::SECRET, null, ucfirst($type) . ' Main');
    }
}
