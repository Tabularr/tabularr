<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tvdb;

use App\Config\SettingsRegistry;
use App\Connections\Tvdb\TvdbClient;
use App\Connections\Tvdb\TvdbCredential;
use App\Connections\Tvdb\TvdbModule;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\InMemoryMetadataProviderTokens;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;
use Tests\Unit\Connections\Tmdb\ScriptedHttpClient;

/** The login token's life on TheTVDB's answers: one login, its reuse, a refused token, a refused key and the 429 retry. */
final class TvdbClientTest extends TestCase
{
    private const string KEY = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

    private RecordingSleeper $clock;

    private InMemoryMetadataProviderTokens $tokens;

    protected function setUp(): void
    {
        $this->clock = new RecordingSleeper();
        $this->tokens = new InMemoryMetadataProviderTokens();
    }

    public function testTheFirstRequestLogsInAndTheNextReusesTheToken(): void
    {
        $http = new ScriptedHttpClient([TvdbAnswers::login(), TvdbAnswers::ok(['id' => 1]), TvdbAnswers::ok(['id' => 2])]);
        $client = $this->client($http);

        $first = $client->get($this->credential(), '/series/1', [], new MetadataProviderPass());
        $second = $client->get($this->credential(), '/series/2', [], new MetadataProviderPass());

        self::assertTrue($first->isSuccess() && $second->isSuccess());
        self::assertSame(['https://api4.thetvdb.com/v4/login', 'https://api4.thetvdb.com/v4/series/1', 'https://api4.thetvdb.com/v4/series/2'], array_column($http->sent, 'url'));
        self::assertContains('Authorization: Bearer token-1', $http->sent[2]['headers']);
        self::assertSame(1, $this->tokens->saves);
    }

    public function testAStoredTokenSkipsTheLogin(): void
    {
        $this->tokens->tokens[TvdbModule::TYPE . ' ' . $this->credential()->keyHash()] = 'stored';
        $http = new ScriptedHttpClient([TvdbAnswers::ok(['id' => 1])]);

        $result = $this->client($http)->get($this->credential(), '/series/1', ['meta' => 'translations'], new MetadataProviderPass());

        self::assertTrue($result->isSuccess());
        self::assertSame('https://api4.thetvdb.com/v4/series/1?meta=translations', $http->sent[0]['url']);
        self::assertContains('Authorization: Bearer stored', $http->sent[0]['headers']);
    }

    public function testARefusedTokenIsDroppedAndTheKeyLogsInOnceMore(): void
    {
        $this->tokens->tokens[TvdbModule::TYPE . ' ' . $this->credential()->keyHash()] = 'expired';
        $http = new ScriptedHttpClient([TvdbAnswers::unauthorized(), TvdbAnswers::login('token-2'), TvdbAnswers::ok(['id' => 1])]);
        $pass = new MetadataProviderPass();

        $result = $this->client($http)->get($this->credential(), '/series/1', [], $pass);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $this->tokens->forgets);
        self::assertSame(['token-2'], array_values($this->tokens->tokens));
        self::assertFalse($pass->isOver());
    }

    public function testATokenRefusedAgainAfterAFreshLoginEndsThePassAsARefusedKey(): void
    {
        $http = new ScriptedHttpClient([TvdbAnswers::login(), TvdbAnswers::unauthorized(), TvdbAnswers::login('token-2'), TvdbAnswers::unauthorized()]);
        $pass = new MetadataProviderPass();

        $result = $this->client($http)->get($this->credential(), '/series/1', [], $pass);

        self::assertTrue($result->isFailure());
        self::assertSame(MetadataProviderFailure::KeyRefused, $result->getFailureReason());
        self::assertSame(MetadataProviderFailure::KeyRefused, $pass->endedBy());
        self::assertSame([], $this->tokens->tokens);
    }

    public function testARefusedLoginSendsNothingElse(): void
    {
        $http = new ScriptedHttpClient([TvdbAnswers::unauthorized()]);
        $pass = new MetadataProviderPass();

        $result = $this->client($http)->get($this->credential(), '/series/1', [], $pass);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString("refused the connection's API key (HTTP 401)", $result->getMessage());
        self::assertCount(1, $http->sent);
        self::assertSame(MetadataProviderFailure::KeyRefused, $pass->endedBy());
    }

    public function testA429WaitsForItsRetryAfterAndRetriesTheSameRequest(): void
    {
        $http = new ScriptedHttpClient([TvdbAnswers::login(), TvdbAnswers::json(429, ['status' => 'failure'], ['retry-after' => '3']), TvdbAnswers::ok(['id' => 1])]);

        $result = $this->client($http)->get($this->credential(), '/series/1', [], new MetadataProviderPass());

        self::assertTrue($result->isSuccess());
        self::assertSame($http->sent[1]['url'], $http->sent[2]['url']);
        self::assertContains(3_000_000, $this->clock->sleeps);
    }

    public function testA404IsNotFoundAndAnErrorAnswerQuotesTheMessage(): void
    {
        $http = new ScriptedHttpClient([TvdbAnswers::login(), TvdbAnswers::json(404, ['status' => 'failure']), TvdbAnswers::json(400, ['status' => 'failure', 'message' => 'InvalidValueType'])]);
        $client = $this->client($http);

        $missing = $client->get($this->credential(), '/series/9', [], new MetadataProviderPass());
        $bad = $client->get($this->credential(), '/updates', [], new MetadataProviderPass());

        self::assertSame(MetadataProviderFailure::NotFound, $missing->getFailureReason());
        self::assertSame(MetadataProviderFailure::BadAnswer, $bad->getFailureReason());
        self::assertStringContainsString('"InvalidValueType"', $bad->getMessage());
    }

    public function testALoginAnswered429IsRateLimitedAndARunOfThemEndsThePass(): void
    {
        $limit = SettingsRegistry::METADATA_PROVIDER_RATE_LIMITED_REQUEST_LIMIT;
        $http = new ScriptedHttpClient(array_fill(0, $limit, TvdbAnswers::json(429, ['status' => 'failure'])));
        $client = $this->client($http);
        $pass = new MetadataProviderPass();

        $first = $client->get($this->credential(), '/series/1', [], $pass);
        for ($i = 1; $i < $limit; $i++) {
            self::assertTrue($client->get($this->credential(), '/series/1', [], $pass)->isFailure());
        }
        $after = $client->get($this->credential(), '/series/2', [], $pass);

        self::assertSame(MetadataProviderFailure::RateLimited, $first->getFailureReason(), 'A title the login kept from being asked counts no failed answer.');
        self::assertSame(MetadataProviderFailure::RateLimited, $pass->endedBy());
        self::assertSame(MetadataProviderFailure::PassEnded, $after->getFailureReason());
        self::assertCount($limit, $http->sent, 'Each batch logs in once, and the pass that ended logs in no more.');
    }

    public function testNoAnswerIsUnreachable(): void
    {
        $http = new ScriptedHttpClient([TvdbAnswers::timeout()]);

        $result = $this->client($http)->get($this->credential(), '/series/1', [], new MetadataProviderPass());

        self::assertTrue($result->isFailure());
        self::assertSame(MetadataProviderFailure::Unreachable, $result->getFailureReason());
    }

    public function testABatchKeepsItsKeys(): void
    {
        $http = new ScriptedHttpClient([TvdbAnswers::login(), TvdbAnswers::ok(['id' => 7]), TvdbAnswers::json(404, [])]);

        $results = $this->client($http)->getMany($this->credential(), [4 => ['path' => '/series/7', 'query' => []], 9 => ['path' => '/series/8', 'query' => []]], new MetadataProviderPass());

        self::assertSame([4, 9], array_keys($results));
        self::assertTrue($results[4]->isSuccess());
        self::assertSame(MetadataProviderFailure::NotFound, $results[9]->getFailureReason());
    }

    public function testTheExpiryIsTheTokensExpClaimElseAboutAMonth(): void
    {
        $exp = time() + 20 * 86_400;
        $jwt = 'eyJhbGciOiJSUzI1NiJ9.' . rtrim(strtr(base64_encode('{"exp":' . $exp . '}'), '+/', '-_'), '=') . '.c2ln';

        self::assertSame($exp, TvdbClient::expiryOf($jwt));
        self::assertEqualsWithDelta(time() + 28 * 86_400, TvdbClient::expiryOf('not-a-jwt'), 5);
    }

    public function testTheTokenIsStoredUnderAHashOfTheKeyAndNeverTheKey(): void
    {
        self::assertSame(hash('sha256', 'thetvdb:' . self::KEY), $this->credential()->keyHash());
        self::assertNotSame(TvdbCredential::forConnectionKey('other')->keyHash(), $this->credential()->keyHash());
    }

    private function credential(): TvdbCredential
    {
        return TvdbCredential::forConnectionKey(self::KEY);
    }

    private function client(ScriptedHttpClient $http): TvdbClient
    {
        $logger = new SpyLogger();

        return new TvdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters($this->clock->now(...), $this->clock->sleep(...)), $logger), $this->tokens, new ResultHandler($logger), $logger);
    }
}
