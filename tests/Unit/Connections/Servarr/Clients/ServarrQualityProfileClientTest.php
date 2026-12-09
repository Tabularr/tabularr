<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** Exercises quality profile reads and score extraction through fake HTTP. */
final class ServarrQualityProfileClientTest extends TestCase
{
    public function testProfilesKeepEveryScoreAndCacheByConnectionAndProfile(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"id":7,"name":"HD","formatItems":[{"format":1,"score":12},{"format":2,"score":-3},{"format":0,"score":8},{"score":9},{"format":3}]}')]);
        $client = new ServarrQualityProfileClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());
        $context = self::context();
        $profile = $client->getQualityProfile($context, 7);
        self::assertNotNull($profile);
        self::assertSame('HD', $profile->name);
        self::assertSame(7, $profile->id);
        self::assertSame($profile, $client->getQualityProfile($context, 7));
        self::assertSame([1 => 12, 2 => -3, 3 => 0], $client->getFormatScores($context, 7));
        $client->getQualityProfile($context, 8);
        $client->getQualityProfile(self::context('https://second.invalid'), 7);
        self::assertSame([
            ['get', 'https://fixture.invalid/api/v3/qualityprofile/7', ['X-Api-Key: key'], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]],
            ['get', 'https://fixture.invalid/api/v3/qualityprofile/8', ['X-Api-Key: key'], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]],
            ['get', 'https://second.invalid/api/v3/qualityprofile/7', ['X-Api-Key: key'], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES, 'timeout' => SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS, 'log_failure' => false]],
        ], $fixture->requests);
    }

    public function testUnknownFieldsAndTransportFailuresLeaveTheProfileUncached(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 503), Fixture::response('{"id":7,"newField":1}'), Fixture::response('{"id":7}')]);
        $tracker = new ServarrFetchFailureTracker();
        $client = new ServarrQualityProfileClient($fixture->logger, $fixture->http, $tracker);
        self::assertSame([], $client->getFormatScores(self::context(), 7));
        self::assertNull($client->getQualityProfile(self::context(), 7));
        self::assertNotNull($client->getQualityProfile(self::context(), 7));
        self::assertCount(3, $fixture->requests);
        self::assertSame(1, $tracker->count());
    }

    private static function context(string $url = 'https://fixture.invalid'): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        return new ServarrContext($meta, '/media', $url, 'key');
    }
    public function testTheProfileListIsReadOnEachCallAndKeepsTheAppsOrder(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('[{"id":4,"name":" Ultra-HD "},{"id":1,"name":"Any"},{"name":"No id"},"junk"]')]);
        $client = new ServarrQualityProfileClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());

        $first = $client->listProfileNames(self::context());
        $second = $client->listProfileNames(self::context());

        self::assertTrue($first->isSuccess());
        self::assertTrue($second->isSuccess());
        self::assertSame([4 => 'Ultra-HD', 1 => 'Any'], $first->getValue());
        self::assertSame('https://fixture.invalid/api/v3/qualityprofile', $fixture->requests[0][1]);
        self::assertCount(2, $fixture->requests);
    }

    public function testAProfileListTheAppDoesNotAnswerIsADependencyFailure(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 503)]);
        $client = new ServarrQualityProfileClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker());

        $listed = $client->listProfileNames(self::context());

        self::assertTrue($listed->isFailure());
        self::assertStringContainsString('did not answer its quality profiles', $listed->getMessage());
    }
}
