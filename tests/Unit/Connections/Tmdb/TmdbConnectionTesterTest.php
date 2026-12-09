<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tmdb;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ProviderProjectKeys;
use App\Connections\Tmdb\TmdbConnectionTester;
use App\Core\Http\HttpClient;
use App\MetadataProvider\MetadataProviderRateLimiters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;

/**
 * The Test button and the connection monitor against TMDB's recorded answers.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class TmdbConnectionTesterTest extends TestCase
{
    private const string V3_KEY = '0123456789abcdef0123456789abcdef';

    private const string READ_TOKEN = 'eyJhbGciOiJIUzI1NiJ9.eyJhdWQiOiJ4In0.c2lnbmF0dXJl';

    public function testAnAcceptedKeyConnects(): void
    {
        [$tester, $http] = $this->tester([TmdbFixtures::response('authentication')]);

        $result = $tester->test('themoviedb', ['type' => 'themoviedb', 'api_key' => self::V3_KEY], []);

        self::assertTrue($result->isSuccess());
        self::assertSame('Connected to TMDB.', $result->getValue()->message);
        self::assertNull($result->getValue()->version);
        self::assertSame('https://api.themoviedb.org/3/authentication?api_key=' . self::V3_KEY, $http->sent[0]['url']);
    }

    public function testAReadAccessTokenTravelsAsABearerHeaderAndNotInTheUrl(): void
    {
        [$tester, $http] = $this->tester([TmdbFixtures::response('authentication')]);

        $result = $tester->test('themoviedb', ['type' => 'themoviedb', 'api_key' => self::READ_TOKEN], []);

        self::assertTrue($result->isSuccess());
        self::assertSame('https://api.themoviedb.org/3/authentication', $http->sent[0]['url']);
        self::assertContains('Authorization: Bearer ' . self::READ_TOKEN, $http->sent[0]['headers']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedKeys(): iterable
    {
        yield 'v3 API key' => ['authentication-401', self::V3_KEY];
        yield 'read access token' => ['authentication-401-bad-read-token', self::READ_TOKEN];
    }

    #[DataProvider('refusedKeys')]
    public function testARefusedOwnKeySaysTheKeyWasRefused(string $fixture, string $key): void
    {
        [$tester] = $this->tester([TmdbFixtures::response($fixture)]);

        $result = $tester->test('themoviedb', ['type' => 'themoviedb', 'api_key' => $key], []);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('TMDB at api.themoviedb.org refused the API key.', $result->getMessage());
    }

    public function testACheckoutWithNoKeyAsksForOneWithoutARequest(): void
    {
        if (ProviderProjectKeys::theMovieDb() !== '') {
            self::markTestSkipped('This build carries a TMDB key.');
        }
        [$tester, $http] = $this->tester([]);

        $result = $tester->test('themoviedb', ['type' => 'themoviedb', 'api_key' => ''], []);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('This build carries no TMDB key. Enter a key of your own.', $result->getMessage());
        self::assertSame([], $http->sent);
    }

    public function testNoAnswerIsUnreachable(): void
    {
        [$tester] = $this->tester([TmdbFixtures::timeout()]);

        $result = $tester->test('themoviedb', ['type' => 'themoviedb', 'api_key' => self::V3_KEY], []);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('TMDB did not answer at api.themoviedb.org', $result->getMessage());
    }

    /**
     * @param list<HttpResponse> $responses
     * @return array{TmdbConnectionTester, ScriptedHttpClient}
     */
    private function tester(array $responses): array
    {
        $http = TmdbFixtures::client($responses);
        $clock = new RecordingSleeper();

        return [new TmdbConnectionTester(new ConnectionHttp($http, new SpyLogger()), new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...))), $http];
    }
}
