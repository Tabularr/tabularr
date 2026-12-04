<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\SignIn;

use App\Connections\Jellyfin\SignIn\JellyfinFamilyApiKeys;
use App\Connections\Jellyfin\SignIn\JellyfinFamilyPasswordSignIn;
use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Core\Http\HttpClient;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * An administrator's username and password sign in and keep the session, and the save turns it
 * into an API key through the shared Jellyfin and Emby key requests.
 */
final class JellyfinFamilyPasswordSignInTest extends TestCase
{
    private const string BASE = 'http://192.168.1.30:8096';

    public function testAnAdministratorsSignInKeepsTheSessionAndCreatesNoKey(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"AccessToken":"session-token","User":{"Policy":{"IsAdministrator":true}}}'),
        ]);

        $result = $this->signIn($fixture)->signIn(self::request('jellyfin'), 'admin', 'pass"word');

        self::assertSame([true, 'session-token'], [$result->isSuccess(), $result->getValue()]);
        self::assertSame([['POST', self::BASE . '/Users/AuthenticateByName']], array_map(static fn(array $request): array => [$request[1], $request[2]], $fixture->requests));
        self::assertSame('{"Username":"admin","Pw":"pass\"word"}', $fixture->requests[0][4]);
    }

    /**
     * The key is the one the list did not hold before, so an older key of the same name is never
     * taken, and Emby's sign-out deletes the device its session made.
     */
    public function testTheSaveCreatesTheKeyAnEmbySessionAsksFor(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"Items":[{"AccessToken":"old-key","AppName":"Tabularr","DateCreated":"2027-01-01T00:00:00Z"}]}'),
            Fixture::response('', 204),
            Fixture::response('{"Items":[{"AccessToken":"old-key","AppName":"Tabularr","DateCreated":"2027-01-01T00:00:00Z"},{"AccessToken":"new-key","AppName":"Tabularr","DateCreated":"2026-11-22T10:00:00Z"}]}'),
            Fixture::response('', 204),
            Fixture::response('', 204),
        ]);
        $signIn = $this->signIn($fixture);

        $key = $signIn->createKey(self::request('emby'), 'session-token');
        $deleted = $signIn->deleteKey(self::request('emby'), 'session-token', 'new-key');
        $signIn->signOut(self::request('emby'), 'session-token');

        self::assertSame([true, 'new-key', true], [$key->isSuccess(), $key->getValue(), $deleted->isSuccess()]);
        self::assertSame(
            [
                ['GET', self::BASE . '/Auth/Keys'],
                ['POST', self::BASE . '/Auth/Keys?app=Tabularr'],
                ['GET', self::BASE . '/Auth/Keys'],
                ['DELETE', self::BASE . '/Auth/Keys/new-key'],
                ['DELETE', self::BASE . '/Devices?Id=client-1'],
            ],
            array_map(static fn(array $request): array => [$request[1], $request[2]], $fixture->requests),
        );
        $headers = $fixture->requests[1][3];
        self::assertIsArray($headers);
        self::assertContains('X-Emby-' . JellyfinFamilyAuth::clientHeader('Tabularr', 'client-1', '0.1.0', 'session-token'), $headers);
    }

    /** The key exists once the server took the request, so a list that fails once is asked for again. */
    public function testAKeyIsReadBackOnASecondList(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"Items":[]}'),
            Fixture::response('', 204),
            Fixture::response('', 503),
            Fixture::response('{"Items":[{"AccessToken":"new-key","AppName":"Tabularr","DateCreated":"2026-11-23T10:00:00Z"}]}'),
        ]);

        $key = $this->signIn($fixture)->createKey(self::request('jellyfin'), 'session-token');

        self::assertSame([true, 'new-key'], [$key->isSuccess(), $key->isSuccess() ? $key->getValue() : '']);
    }

    /** A save that cannot read its key back is refused, and the refusal says a key is left on the server. */
    public function testAKeyThatCannotBeReadBackIsNamedInTheRefusal(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"Items":[]}'),
            Fixture::response('', 204),
            Fixture::response('', 503),
            Fixture::response('', 503),
        ]);

        $key = $this->signIn($fixture)->createKey(self::request('jellyfin'), 'session-token');

        self::assertSame(
            [false, "Jellyfin created an API key that could not be read back. Delete the newest Tabularr key under Jellyfin's API Keys, then try again."],
            [$key->isSuccess(), $key->getMessage()],
        );
    }

    public function testEmbyAlsoReadsTheClientHeaderUnderItsOwnName(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 401)]);

        $result = $this->signIn($fixture)->signIn(self::request('emby'), 'admin', 'secret');

        self::assertTrue($result->isFailure());
        $headers = $fixture->requests[0][3];
        self::assertIsArray($headers);
        $client = JellyfinFamilyAuth::clientHeader('Tabularr', 'client-1', '0.1.0');
        self::assertContains($client, $headers);
        self::assertContains('X-Emby-' . $client, $headers);
    }

    public function testAWrongPasswordSaysSoAndSendsNothingElse(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('', 401)]);

        $result = $this->signIn($fixture)->signIn(self::request('emby'), 'admin', 'wrong');

        self::assertSame([false, ResultSubtype::InvalidArgumentFailure, 'Emby did not accept this username and password.'], [$result->isSuccess(), $result->getSubtype(), $result->getMessage()]);
        self::assertCount(1, $fixture->requests);
    }

    public function testAnotherUserSignsOutAndCreatesNoKey(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"AccessToken":"session-token","User":{"Policy":{"IsAdministrator":false}}}'),
            Fixture::response('', 204),
        ]);

        $result = $this->signIn($fixture)->signIn(self::request('jellyfin'), 'viewer', 'secret');

        self::assertSame([false, ResultSubtype::InvalidArgumentFailure], [$result->isSuccess(), $result->getSubtype()]);
        self::assertSame(self::BASE . '/Sessions/Logout', $fixture->requests[1][2]);
    }

    /** Emby lets only an administrator delete a device, so another user's session is signed out instead. */
    public function testAnotherEmbyUserSignsOutThoughItMayNotDeleteItsDevice(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [
            Fixture::response('{"AccessToken":"session-token","User":{"Policy":{"IsAdministrator":false}}}'),
            Fixture::response('User viewer does not have access to ManageServer feature.', 403),
            Fixture::response('', 204),
        ]);

        $result = $this->signIn($fixture)->signIn(self::request('emby'), 'viewer', 'secret');

        self::assertTrue($result->isFailure());
        self::assertSame(
            [['POST', self::BASE . '/Users/AuthenticateByName'], ['DELETE', self::BASE . '/Devices?Id=client-1'], ['POST', self::BASE . '/Sessions/Logout']],
            array_map(static fn(array $request): array => [$request[1], $request[2]], $fixture->requests),
        );
    }

    public function testABlankUsernameSendsNothing(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);

        $result = $this->signIn($fixture)->signIn(self::request('jellyfin'), ' ', 'secret');

        self::assertSame([false, []], [$result->isSuccess(), $fixture->requests]);
    }

    private function signIn(Fixture $fixture): JellyfinFamilyPasswordSignIn
    {
        $http = new ConnectionHttp($fixture->http, $fixture->logger);

        return new JellyfinFamilyPasswordSignIn($http, new JellyfinFamilyApiKeys($http, new ResultHandler($fixture->logger), $fixture->logger));
    }

    private static function request(string $type): SignInRequest
    {
        return new SignInRequest($type, self::BASE, '', '', 'client-1', 'Tabularr', '0.1.0');
    }
}
