<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tvdb;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ProviderProjectKeys;
use App\Connections\Tvdb\TvdbConnectionTester;
use App\Connections\Tvdb\TvdbCredential;
use App\Connections\Tvdb\TvdbModule;
use App\Core\Http\HttpClient;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderRateLimiters;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\InMemoryMetadataProviderTokens;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;
use Tests\Unit\Connections\Tmdb\ScriptedHttpClient;

/**
 * The Test button and the connection monitor against TheTVDB's login and the token it shares
 * with the passes.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class TvdbConnectionTesterTest extends TestCase
{
    private const string KEY = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

    private InMemoryMetadataProviderTokens $tokens;

    protected function setUp(): void
    {
        $this->tokens = new InMemoryMetadataProviderTokens();
    }

    public function testAnAcceptedKeyConnects(): void
    {
        [$tester, $http] = $this->tester([TvdbAnswers::login()]);

        $result = $tester->test('thetvdb', ['type' => 'thetvdb', 'api_key' => self::KEY], []);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Connected to TVDB.', $result->getValue()->message);
        self::assertSame('https://api4.thetvdb.com/v4/login', $http->sent[0]['url']);
        self::assertStringNotContainsString(self::KEY, $http->sent[0]['url'], 'The key travels in the body.');
    }

    public function testARefusedOwnKeySaysTheKeyWasRefused(): void
    {
        [$tester] = $this->tester([TvdbAnswers::unauthorized()]);

        $result = $tester->test('thetvdb', ['type' => 'thetvdb', 'api_key' => self::KEY], []);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('TVDB at api4.thetvdb.com refused the API key.', $result->getMessage());
    }

    public function testALoginWithoutATokenFails(): void
    {
        [$tester] = $this->tester([TvdbAnswers::json(200, ['status' => 'success', 'data' => []])]);

        $result = $tester->test('thetvdb', ['type' => 'thetvdb', 'api_key' => self::KEY], []);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('without a token', $result->getMessage());
    }

    public function testACheckoutWithNoKeyAsksForOneWithoutARequest(): void
    {
        if (ProviderProjectKeys::theTvdb() !== '') {
            self::markTestSkipped('This build carries a TVDB key.');
        }
        [$tester, $http] = $this->tester([]);

        $result = $tester->test('thetvdb', ['type' => 'thetvdb', 'api_key' => ''], []);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('This build carries no TVDB key. Enter a key of your own.', $result->getMessage());
        self::assertSame([], $http->sent);
    }

    public function testNoAnswerIsUnreachable(): void
    {
        [$tester] = $this->tester([TvdbAnswers::timeout()]);

        $result = $tester->test('thetvdb', ['type' => 'thetvdb', 'api_key' => self::KEY], []);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('TVDB did not answer at api4.thetvdb.com', $result->getMessage());
    }

    public function testALoginStoresItsTokenAndTheNextTestOnlyProbesWithIt(): void
    {
        [$tester, $http] = $this->tester([TvdbAnswers::login('token-1'), TvdbAnswers::ok([['id' => 1, 'name' => 'Male']])]);

        self::assertTrue($tester->test('thetvdb', ['type' => 'thetvdb', 'api_key' => self::KEY], [])->isSuccess());
        $second = $tester->test('thetvdb', ['type' => 'thetvdb', 'api_key' => self::KEY], []);

        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame('Connected to TVDB.', $second->getValue()->message);
        self::assertSame(1, $this->tokens->saves, 'The login\'s token is stored for the passes and the next test.');
        self::assertSame(['https://api4.thetvdb.com/v4/login', 'https://api4.thetvdb.com/v4' . TvdbConnectionTester::PROBE_PATH], array_column($http->sent, 'url'));
        self::assertContains('Authorization: Bearer token-1', $http->sent[1]['headers']);
    }

    public function testAStoredTokenIsProvedByOneGetWithoutALogin(): void
    {
        $this->storeToken('stored-token');
        [$tester, $http] = $this->tester([TvdbAnswers::ok([['id' => 1, 'name' => 'Male']])]);

        $result = $tester->test('thetvdb', ['type' => 'thetvdb', 'api_key' => self::KEY], []);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(1, $http->sent, 'A living token sends no login.');
        self::assertContains('Authorization: Bearer stored-token', $http->sent[0]['headers']);
        self::assertSame(0, $this->tokens->saves);
    }

    public function testARefusedStoredTokenIsDroppedAndTheKeyLogsInAgain(): void
    {
        $this->storeToken('expired-token');
        [$tester, $http] = $this->tester([TvdbAnswers::unauthorized(), TvdbAnswers::login('token-2')]);

        $result = $tester->test('thetvdb', ['type' => 'thetvdb', 'api_key' => self::KEY], []);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['https://api4.thetvdb.com/v4' . TvdbConnectionTester::PROBE_PATH, 'https://api4.thetvdb.com/v4/login'], array_column($http->sent, 'url'));
        self::assertSame(1, $this->tokens->forgets);
        self::assertSame(['thetvdb ' . TvdbCredential::forConnectionKey(self::KEY)->keyHash() => 'token-2'], $this->tokens->tokens);
    }

    public function testAProbeThatFailsOtherwiseFailsTheTestWithoutALogin(): void
    {
        $this->storeToken('stored-token');
        [$tester, $http] = $this->tester([TvdbAnswers::json(503, ['status' => 'failure'])]);

        $result = $tester->test('thetvdb', ['type' => 'thetvdb', 'api_key' => self::KEY], []);

        self::assertTrue($result->isFailure());
        self::assertCount(1, $http->sent);
        self::assertSame(0, $this->tokens->forgets);
    }

    private function storeToken(string $token): void
    {
        self::assertTrue($this->tokens->save(TvdbModule::TYPE, TvdbCredential::forConnectionKey(self::KEY)->keyHash(), $token, time() + 86_400)->isSuccess());
        $this->tokens->saves = 0;
    }

    /**
     * @param list<HttpResponse> $responses
     * @return array{TvdbConnectionTester, ScriptedHttpClient}
     */
    private function tester(array $responses): array
    {
        $http = new ScriptedHttpClient($responses);
        $clock = new RecordingSleeper();
        $logger = new SpyLogger();
        $tester = new TvdbConnectionTester(new ConnectionHttp($http, $logger), new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), $this->tokens, new ResultHandler($logger));

        return [$tester, $http];
    }
}
