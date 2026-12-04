<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Config\SettingsRegistry;
use App\Connections\Tmdb\TmdbClient;
use App\Connections\Tmdb\TmdbCredential;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiter;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;

/** The provider pass rules on TMDB's answers: the 429 retry, the run of network failures and the refused key. */
final class TmdbClientTest extends TestCase
{
    private const string V3_KEY = '0123456789abcdef0123456789abcdef';

    private RecordingSleeper $clock;

    protected function setUp(): void
    {
        $this->clock = new RecordingSleeper();
    }

    public function testAnAcceptedAnswerIsTheDecodedBody(): void
    {
        $http = TmdbFixtures::client([TmdbFixtures::response('authentication')]);

        $result = $this->client($http)->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/authentication', [], new MetadataProviderPass());

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()['success']);
    }

    public function testA429WaitsForItsRetryAfterAndRetriesTheSameRequest(): void
    {
        $http = TmdbFixtures::client([
            TmdbFixtures::response('rate-limited-429', ['retry-after' => '2']),
            TmdbFixtures::response('authentication'),
        ]);

        $result = $this->client($http)->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/authentication', [], new MetadataProviderPass());

        self::assertTrue($result->isSuccess());
        self::assertSame($http->sent[0], $http->sent[1]);
        self::assertContains(2_000_000, $this->clock->sleeps);
    }

    public function testA429WithoutRetryAfterWaitsTheDefault(): void
    {
        $http = TmdbFixtures::client([
            TmdbFixtures::response('rate-limited-429'),
            TmdbFixtures::response('authentication'),
        ]);

        $result = $this->client($http)->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/authentication', [], new MetadataProviderPass());

        self::assertTrue($result->isSuccess());
        self::assertContains(SettingsRegistry::METADATA_PROVIDER_RATE_LIMIT_WAIT_SECONDS * 1_000_000, $this->clock->sleeps);
    }

    public function testA429RetriesThreeTimesAndThenFailsWithoutEndingThePass(): void
    {
        $http = TmdbFixtures::client(array_fill(0, 4, TmdbFixtures::response('rate-limited-429', ['retry-after' => '1'])));
        $pass = new MetadataProviderPass();

        $result = $this->client($http)->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/authentication', [], $pass);

        self::assertTrue($result->isFailure());
        self::assertSame(MetadataProviderFailure::RateLimited, $result->getFailureReason());
        self::assertCount(1 + SettingsRegistry::METADATA_PROVIDER_RATE_LIMIT_RETRIES, $http->sent);
        self::assertFalse($pass->isOver());
    }

    public function testARetryAfterPastTheCapIsCutToIt(): void
    {
        $response = TmdbFixtures::response('rate-limited-429', ['retry-after' => '86400']);

        self::assertSame(SettingsRegistry::METADATA_PROVIDER_RETRY_AFTER_CAP_SECONDS, MetadataProviderRequests::retryAfterSeconds($response));
    }

    public function testFiveTimeoutsInARowEndThePassAndTheNextCallSendsNothing(): void
    {
        $limit = SettingsRegistry::METADATA_PROVIDER_NETWORK_FAILURE_LIMIT;
        $http = TmdbFixtures::client(array_fill(0, $limit, TmdbFixtures::timeout()));
        $client = $this->client($http);
        $pass = new MetadataProviderPass();

        for ($i = 1; $i <= $limit; $i++) {
            $result = $client->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/movie/' . $i, [], $pass);
            self::assertTrue($result->isFailure());
            self::assertSame(MetadataProviderFailure::Unreachable, $result->getFailureReason());
            self::assertSame($i === $limit, $pass->isOver());
        }
        $after = $client->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/movie/9', [], $pass);

        self::assertTrue($after->isFailure());
        self::assertSame(MetadataProviderFailure::PassEnded, $after->getFailureReason());
        self::assertCount($limit, $http->sent);
        self::assertSame(MetadataProviderFailure::Unreachable, $pass->endedBy());
    }

    public function testAnAnswerBreaksARunOfTimeouts(): void
    {
        $limit = SettingsRegistry::METADATA_PROVIDER_NETWORK_FAILURE_LIMIT;
        $responses = array_fill(0, $limit - 1, TmdbFixtures::timeout());
        $responses[] = TmdbFixtures::response('authentication');
        $responses[] = TmdbFixtures::timeout();
        $client = $this->client(TmdbFixtures::client($responses));
        $pass = new MetadataProviderPass();

        $answered = 0;
        foreach ($responses as $_) {
            $answered += $client->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/authentication', [], $pass)->isSuccess() ? 1 : 0;
        }

        self::assertSame(1, $answered);
        self::assertFalse($pass->isOver());
    }

    public function testARefusedKeyEndsThePass(): void
    {
        $http = TmdbFixtures::client([TmdbFixtures::response('authentication-401')]);
        $pass = new MetadataProviderPass();

        $result = $this->client($http)->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/movie/603', [], $pass);

        self::assertTrue($result->isFailure());
        self::assertSame(MetadataProviderFailure::KeyRefused, $result->getFailureReason());
        self::assertStringContainsString('refused the connection\'s API key (HTTP 401)', $result->getMessage());
        self::assertSame(MetadataProviderFailure::KeyRefused, $pass->endedBy());
    }

    public function testNoKeyAtAllEndsThePassWithoutARequest(): void
    {
        $http = TmdbFixtures::client([]);
        $pass = new MetadataProviderPass();

        $result = $this->client($http)->get(TmdbCredential::forConnectionKey(''), '/movie/603', [], $pass);

        self::assertTrue($result->isFailure());
        self::assertSame(MetadataProviderFailure::KeyRefused, $result->getFailureReason());
        self::assertSame([], $http->sent);
        self::assertTrue($pass->isOver());
    }

    public function testRequestsWaitTheirTurnUnderTheRateLimit(): void
    {
        $http = TmdbFixtures::client([TmdbFixtures::response('authentication'), TmdbFixtures::response('authentication')]);
        $client = $this->client($http);

        $first = $client->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/authentication', [], new MetadataProviderPass());
        $second = $client->get(TmdbCredential::forConnectionKey(self::V3_KEY), '/authentication', [], new MetadataProviderPass());

        self::assertTrue($first->isSuccess() && $second->isSuccess());
        self::assertSame([intdiv(1_000_000, MetadataProviderRateLimiter::REQUESTS_PER_SECOND)], $this->clock->sleeps);
    }

    private function client(ScriptedHttpClient $http): TmdbClient
    {
        return new TmdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters($this->clock->now(...), $this->clock->sleep(...)), new SpyLogger()));
    }
}
