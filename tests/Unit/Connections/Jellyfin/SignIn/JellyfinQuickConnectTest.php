<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\SignIn;

use App\Connections\Jellyfin\SignIn\JellyfinFamilyApiKeys;
use App\Connections\Jellyfin\SignIn\JellyfinQuickConnect;
use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\SignIn\SignInAddress;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Core\Http\HttpClient;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** Quick Connect holds an administrator's approved session, and the save turns it into an API key. */
final class JellyfinQuickConnectTest extends TestCase
{
    private const string BASE = 'http://192.168.1.30:8096';

    public function testStartShowsTheCodeAndLinksToQuickConnectOnTheWebAddress(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"Secret":"s3cret","Code":"123456"}')]);

        $result = $this->quickConnect($fixture)->start(self::request(webUrl: 'https://jellyfin.example.com/'));

        self::assertTrue($result->isSuccess());
        $challenge = $result->getValue();
        self::assertSame(['123456', 'https://jellyfin.example.com/web/#/quickconnect', ['secret' => 's3cret']], [$challenge->code, $challenge->approveUrl, $challenge->state]);
        self::assertSame(['request', 'POST', self::BASE . '/QuickConnect/Initiate'], array_slice($fixture->requests[0], 0, 3));
        $headers = $fixture->requests[0][3];
        self::assertIsArray($headers);
        self::assertContains(JellyfinFamilyAuth::clientHeader('Tabularr', 'client-1', '0.1.0'), $headers);
    }

    public function testStartSaysQuickConnectIsOffWhenTheServerRefusesIt(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 401)]);

        $result = $this->quickConnect($fixture)->start(self::request());

        self::assertSame([false, ResultSubtype::InvalidArgumentFailure], [$result->isSuccess(), $result->getSubtype()]);
        self::assertStringContainsString('Quick Connect is off', $result->getMessage());
    }

    public function testStartWithoutAnAddressSendsNothing(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);

        $result = $this->quickConnect($fixture)->start(self::request(baseUrl: ''));

        self::assertSame([false, []], [$result->isSuccess(), $fixture->requests]);
    }

    public function testFinishWaitsUntilTheCodeIsApproved(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"Authenticated":false}')]);

        $result = $this->quickConnect($fixture)->finish(self::request(), ['secret' => 's3cret']);

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->pending);
        self::assertSame(self::BASE . '/QuickConnect/Connect?secret=s3cret', $fixture->requests[0][2]);
    }

    /** Finish creates no key, so a dialog that never saves leaves nothing under API Keys. */
    public function testAnAdministratorsApprovalHoldsTheSessionAndCreatesNoKey(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"Authenticated":true}'),
            Fixture::response('{"AccessToken":"session-token","User":{"Policy":{"IsAdministrator":true}}}'),
        ]);

        $result = $this->quickConnect($fixture)->finish(self::request(), ['secret' => 's3cret']);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertFalse($outcome->pending);
        self::assertSame('session-token', $outcome->servers[0]->token);
        self::assertEquals([new SignInAddress('192.168.1.30', 8096, false, true)], $outcome->servers[0]->addresses);
        self::assertSame(
            [
                ['GET', self::BASE . '/QuickConnect/Connect?secret=s3cret'],
                ['POST', self::BASE . '/Users/AuthenticateWithQuickConnect'],
            ],
            array_map(static fn(array $request): array => [$request[1], $request[2]], $fixture->requests),
        );
        self::assertSame('{"Secret":"s3cret"}', $fixture->requests[1][4]);
    }

    /** The created key is the one the list did not hold before, whatever the other keys' dates say. */
    public function testCreateKeyReadsBackTheOneNewKey(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"Items":[{"AccessToken":"old-key","AppName":"Tabularr","DateCreated":"2027-01-01T00:00:00Z"},{"AccessToken":"other","AppName":"Other","DateCreated":"2026-12-01T00:00:00Z"}]}'),
            Fixture::response('', 204),
            Fixture::response('{"Items":[{"AccessToken":"old-key","AppName":"Tabularr","DateCreated":"2027-01-01T00:00:00Z"},{"AccessToken":"other","AppName":"Other","DateCreated":"2026-12-01T00:00:00Z"},{"AccessToken":"new-key","AppName":"Tabularr","DateCreated":"2026-11-21T10:00:00Z"}]}'),
        ]);

        $result = $this->quickConnect($fixture)->createKey(self::request(), 'session-token');

        self::assertSame([true, 'new-key'], [$result->isSuccess(), $result->isSuccess() ? $result->getValue() : null]);
        self::assertSame(
            [['GET', self::BASE . '/Auth/Keys'], ['POST', self::BASE . '/Auth/Keys?app=Tabularr'], ['GET', self::BASE . '/Auth/Keys']],
            array_map(static fn(array $request): array => [$request[1], $request[2]], $fixture->requests),
        );
        $headers = $fixture->requests[1][3];
        self::assertIsArray($headers);
        self::assertContains(JellyfinFamilyAuth::clientHeader('Tabularr', 'client-1', '0.1.0', 'session-token'), $headers);
    }

    public function testCreateKeyFailsWhenJellyfinRefuses(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"Items":[]}'),
            Fixture::response('', 403),
        ]);

        $result = $this->quickConnect($fixture)->createKey(self::request(), 'session-token');

        self::assertSame([false, 'Jellyfin did not create an API key and answered HTTP 403.'], [$result->isSuccess(), $result->getMessage()]);
    }

    public function testDeleteKeyRemovesTheKeyWithTheSession(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 204)]);

        $result = $this->quickConnect($fixture)->deleteKey(self::request(), 'session-token', 'new-key');

        self::assertTrue($result->isSuccess());
        self::assertSame(['DELETE', self::BASE . '/Auth/Keys/new-key'], [$fixture->requests[0][1], $fixture->requests[0][2]]);
        $headers = $fixture->requests[0][3];
        self::assertIsArray($headers);
        self::assertContains(JellyfinFamilyAuth::clientHeader('Tabularr', 'client-1', '0.1.0', 'session-token'), $headers);
    }

    public function testSignOutEndsTheSession(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 204)]);

        $this->quickConnect($fixture)->signOut(self::request(), 'session-token');

        self::assertSame(['POST', self::BASE . '/Sessions/Logout'], [$fixture->requests[0][1], $fixture->requests[0][2]]);
    }

    public function testAnotherUsersApprovalSignsOutAndCreatesNoKey(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"Authenticated":true}'),
            Fixture::response('{"AccessToken":"session-token","User":{"Policy":{"IsAdministrator":false}}}'),
            Fixture::response('', 204),
        ]);

        $result = $this->quickConnect($fixture)->finish(self::request(), ['secret' => 's3cret']);

        self::assertSame([false, ResultSubtype::InvalidArgumentFailure], [$result->isSuccess(), $result->getSubtype()]);
        self::assertSame(['GET', 'POST', 'POST'], array_column($fixture->requests, 1));
        self::assertSame(self::BASE . '/Sessions/Logout', $fixture->requests[2][2]);
    }

    public function testAnExpiredCodeSaysToUseQuickConnectAgain(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 404)]);

        $result = $this->quickConnect($fixture)->finish(self::request(), ['secret' => 's3cret']);

        self::assertSame([false, NameMark::fromStars('The Quick Connect code expired. *Use Quick Connect* again.')], [$result->isSuccess(), $result->getMessage()]);
    }

    public function testTheSignInNamesItselfAsTheDialogShowsIt(): void
    {
        $signIn = $this->quickConnect(new Fixture(self::createStub(HttpClient::class), [Fixture::response()]));

        self::assertSame([['jellyfin'], 'Use Quick Connect', false, true], [$signIn->types(), $signIn->buttonLabel(), $signIn->returnsHere(), $signIn->needsAddress()]);
    }

    /** Jellyfin opens the session at the approval, so a code nobody finished signs in to reach it and signs it out. */
    public function testAbandoningAnApprovedCodeSignsItsSessionOut(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"AccessToken":"session-token","User":{"Policy":{"IsAdministrator":true}}}'),
            Fixture::response('', 204),
        ]);

        $result = $this->quickConnect($fixture)->abandon(self::request(), ['secret' => 's3cret']);

        self::assertSame([true, true], [$result->isSuccess(), $result->getValue()]);
        self::assertSame(
            [['POST', self::BASE . '/Users/AuthenticateWithQuickConnect'], ['POST', self::BASE . '/Sessions/Logout']],
            array_map(static fn(array $request): array => [$request[1], $request[2]], $fixture->requests),
        );
        $headers = $fixture->requests[1][3];
        self::assertIsArray($headers);
        self::assertContains(JellyfinFamilyAuth::clientHeader('Tabularr', 'client-1', '0.1.0', 'session-token'), $headers);
    }

    /** A code nobody approved has no session, which Jellyfin says with a 404 and nothing logs. */
    public function testAbandoningACodeNobodyApprovedSendsNothingMore(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 404)]);

        $result = $this->quickConnect($fixture)->abandon(self::request(), ['secret' => 's3cret']);

        self::assertSame([true, false], [$result->isSuccess(), $result->getValue()]);
        self::assertSame(1, count($fixture->requests));
        self::assertFalse($this->quickConnect($fixture)->abandon(self::request(), [])->getValue());
        self::assertSame(1, count($fixture->requests));
    }

    /** A create that got no answer may have made the key, so the key is read back and saved rather than left behind. */
    public function testCreateKeyReadsBackAKeyWhoseCreateGotNoAnswer(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"Items":[]}'),
            Fixture::response('', 0),
            Fixture::response('', 0),
            Fixture::response('{"Items":[{"AccessToken":"new-key","AppName":"Tabularr","DateCreated":"2026-11-21T10:00:00Z"}]}'),
        ]);

        $result = $this->quickConnect($fixture)->createKey(self::request(), 'session-token');

        self::assertSame([true, 'new-key'], [$result->isSuccess(), $result->isSuccess() ? $result->getValue() : null]);
    }

    /** A create that got no answer and made no key fails as unreachable, and one nobody can read back names what to delete. */
    public function testCreateKeySaysWhatACreateThatGotNoAnswerLeft(): void
    {
        $none = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"Items":[]}'), Fixture::response('', 0), Fixture::response('{"Items":[]}')]);
        $unread = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"Items":[]}'), Fixture::response('', 204), Fixture::response('', 0), Fixture::response('', 0)]);

        $noKey = $this->quickConnect($none)->createKey(self::request(), 'session-token');
        $leftover = $this->quickConnect($unread)->createKey(self::request(), 'session-token');

        self::assertSame([true, true], [$noKey->isFailure(), $leftover->isFailure()]);
        self::assertStringContainsString('did not answer at', $noKey->getMessage());
        self::assertStringContainsString('Delete the newest Tabularr key', $leftover->getMessage());
    }

    /** A session Jellyfin no longer accepts has nothing to sign out, so it says nothing. */
    public function testSigningOutASessionThatIsGoneIsNoWarning(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 401)]);
        $warnings = 0;
        $logger = self::createStub(\App\Core\Logging\LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function () use (&$warnings): void {
            $warnings++;
        });
        $http = new ConnectionHttp($fixture->http, $logger);

        (new JellyfinFamilyApiKeys($http, new ResultHandler($logger), $logger))->signOut(self::request(), 'session-token');

        self::assertSame(0, $warnings);
        self::assertSame(1, count($fixture->requests));
    }

    private function quickConnect(Fixture $fixture): JellyfinQuickConnect
    {
        $http = new ConnectionHttp($fixture->http, $fixture->logger);

        return new JellyfinQuickConnect($http, new JellyfinFamilyApiKeys($http, new ResultHandler($fixture->logger), $fixture->logger));
    }

    private static function request(string $baseUrl = self::BASE, string $webUrl = ''): SignInRequest
    {
        return new SignInRequest('jellyfin', $baseUrl, $webUrl, '', 'client-1', 'Tabularr', '0.1.0');
    }
}
