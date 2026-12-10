<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Plex\SignIn;

use App\Connections\Plex\SignIn\PlexPinSignIn;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\SignIn\SignInAddress;
use App\Connections\Registry\SignIn\SignInChallenge;
use App\Connections\Registry\SignIn\SignInOutcome;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Connections\Registry\SignIn\SignInServer;
use App\Core\Http\HttpClient;
use App\Core\Models\ResultSubtype;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/** The Plex sign-in asks plex.tv for a PIN, then for its token, then for the account's servers. */
final class PlexPinSignInTest extends TestCase
{
    private const string RETURN_URL = 'http://192.168.1.20:7676/settings/connections/sign-in/return';

    private const string EARLIER_DEVICE = '0123456789abcdef0123456789abcdef';

    public function testStartAsksForAStrongPinAndSendsTheBrowserBackToTheApp(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"id":42,"code":"abcd1234efgh","expiresIn":1800}', 201)]);

        $result = $this->signIn($fixture)->start(self::request());

        self::assertTrue($result->isSuccess());
        $challenge = $result->getValue();
        self::assertInstanceOf(SignInChallenge::class, $challenge);
        self::assertSame(['pin' => '42'], $challenge->state);
        self::assertSame(1800, $challenge->expiresInSeconds);
        self::assertSame(
            'https://app.plex.tv/auth#?clientID=client-1&code=abcd1234efgh&context%5Bdevice%5D%5Bproduct%5D=Tabularr&forwardUrl='
            . rawurlencode(self::RETURN_URL),
            $challenge->approveUrl,
        );
        self::assertSame(['request', 'POST', 'https://plex.tv/api/v2/pins?strong=true'], array_slice($fixture->requests[0], 0, 3));
        $headers = $fixture->requests[0][3];
        self::assertIsArray($headers);
        self::assertContains('X-Plex-Client-Identifier: client-1', $headers);
        self::assertContains('X-Plex-Product: Tabularr', $headers);
    }

    /**
     * A sign-in from the desktop window names no page to come back to, because its page opens in
     * the person's web browser, which holds no Tabularr session, so plex.tv gets no forward
     * address and keeps its own page open after the approval.
     */
    public function testStartWithNoReturnPageSendsPlexNoForwardAddress(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"id":42,"code":"abcd1234efgh","expiresIn":1800}', 201)]);

        $result = $this->signIn($fixture)->start(new SignInRequest('plex', '', '', '', 'client-1', 'Tabularr', '0.1.0'));

        self::assertTrue($result->isSuccess());
        $challenge = $result->getValue();
        self::assertInstanceOf(SignInChallenge::class, $challenge);
        self::assertSame(
            'https://app.plex.tv/auth#?clientID=client-1&code=abcd1234efgh&context%5Bdevice%5D%5Bproduct%5D=Tabularr',
            $challenge->approveUrl,
        );
    }

    public function testStartFailsWhenPlexAnswersNoPin(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"errors":[]}', 429)]);

        $result = $this->signIn($fixture)->start(self::request());

        self::assertSame([false, ResultSubtype::DependencyFailure], [$result->isSuccess(), $result->getSubtype()]);
        self::assertStringContainsString('HTTP 429', $result->getMessage());
    }

    public function testFinishWaitsWhilePlexHasNoTokenForThePin(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"id":42,"authToken":null}')]);

        $result = $this->signIn($fixture)->finish(self::request(), ['pin' => '42']);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SignInOutcome::class, $outcome);
        self::assertTrue($outcome->pending);
        self::assertSame('https://plex.tv/api/v2/pins/42', $fixture->requests[0][2]);
    }

    public function testFinishListsTheServersWithTheirOwnTokensLocalAndSecureFirst(): void
    {
        $resources = json_encode([
            ['name' => 'Player', 'provides' => 'player', 'connections' => []],
            [
                'name' => 'Lab Server',
                'clientIdentifier' => 'f3a9c0e1d2b4a6c8e0f1a2b3c4d5e6f7a8b9c0d1',
                'provides' => 'server',
                'owned' => true,
                'accessToken' => 'server-token',
                'httpsRequired' => false,
                'connections' => [
                    ['protocol' => 'https', 'address' => '203.0.113.5', 'port' => 32400, 'uri' => 'https://203-0-113-5.abc.plex.direct:32400', 'local' => false, 'relay' => false, 'IPv6' => false],
                    ['protocol' => 'https', 'address' => '192.168.1.10', 'port' => 32400, 'uri' => 'https://192-168-1-10.abc.plex.direct:32400', 'local' => true, 'relay' => false, 'IPv6' => false],
                    ['protocol' => 'https', 'address' => '198.51.100.1', 'port' => 8443, 'uri' => 'https://198-51-100-1.abc.plex.direct:8443', 'local' => false, 'relay' => true, 'IPv6' => false],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"authToken":"account-token"}'), Fixture::response($resources)]);

        $result = $this->signIn($fixture)->finish(self::request(), ['pin' => '42']);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertFalse($outcome->pending);
        self::assertCount(1, $outcome->servers);
        $server = $outcome->servers[0];
        self::assertSame(['Lab Server', true, 'server-token', 'f3a9c0e1d2b4a6c8e0f1a2b3c4d5e6f7a8b9c0d1'], [$server->name, $server->owned, $server->token, $server->id]);
        self::assertEquals([
            new SignInAddress('192-168-1-10.abc.plex.direct', 32400, true, true),
            new SignInAddress('192.168.1.10', 32400, false, true),
            new SignInAddress('203-0-113-5.abc.plex.direct', 32400, true, false),
        ], $server->addresses);
        $headers = $fixture->requests[1][3];
        self::assertIsArray($headers);
        self::assertContains('X-Plex-Token: account-token', $headers);
        self::assertSame('https://clients.plex.tv/api/v2/resources?includeHttps=1&includeRelay=0&includeIPv6=0', $fixture->requests[1][2]);
    }

    public function testADockerBridgeAddressComesAfterTheServersOtherLocalOnes(): void
    {
        $resources = json_encode([[
            'name' => 'Lab', 'provides' => 'server', 'owned' => true, 'accessToken' => 't', 'httpsRequired' => false,
            'connections' => [
                ['protocol' => 'https', 'address' => '172.17.0.1', 'port' => 32400, 'uri' => 'https://172-17-0-1.abc.plex.direct:32400', 'local' => true],
                ['protocol' => 'https', 'address' => '192.168.1.30', 'port' => 32400, 'uri' => 'https://192-168-1-30.abc.plex.direct:32400', 'local' => true],
            ],
        ]], JSON_THROW_ON_ERROR);
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"authToken":"account-token"}'), Fixture::response($resources)]);

        $result = $this->signIn($fixture)->finish(self::request(), ['pin' => '42']);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            ['192-168-1-30.abc.plex.direct', '192.168.1.30', '172-17-0-1.abc.plex.direct', '172.17.0.1'],
            array_map(static fn(SignInAddress $address): string => $address->address, $result->getValue()->servers[0]->addresses),
        );
    }

    public function testFinishOffersNoPlainAddressForAServerThatRequiresSecureConnections(): void
    {
        $resources = json_encode([[
            'name' => 'Strict', 'provides' => 'server', 'owned' => true, 'accessToken' => 't', 'httpsRequired' => true,
            'connections' => [['protocol' => 'https', 'address' => '192.168.1.10', 'port' => 32400, 'uri' => 'https://192-168-1-10.abc.plex.direct:32400', 'local' => true]],
        ]], JSON_THROW_ON_ERROR);
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"authToken":"account-token"}'), Fixture::response($resources)]);

        $outcome = $this->signIn($fixture)->finish(self::request(), ['pin' => '42'])->getValue();

        self::assertEquals([new SignInAddress('192-168-1-10.abc.plex.direct', 32400, true, true)], $outcome->servers[0]->addresses);
    }

    /** The account token opens the whole account, so a server without a token of its own is left out rather than given it. */
    public function testAServerWithoutItsOwnTokenIsLeftOutAndNeverGetsTheAccountToken(): void
    {
        $connection = ['protocol' => 'https', 'address' => '192.168.1.10', 'port' => 32400, 'uri' => 'https://192-168-1-10.abc.plex.direct:32400', 'local' => true];
        $resources = json_encode([
            ['name' => 'No Token', 'provides' => 'server', 'owned' => false, 'connections' => [$connection]],
            ['name' => 'Blank Token', 'provides' => 'server', 'owned' => true, 'accessToken' => '', 'connections' => [$connection]],
            ['name' => 'Own Token', 'provides' => 'server', 'owned' => true, 'accessToken' => 'server-token', 'connections' => [$connection]],
        ], JSON_THROW_ON_ERROR);
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"authToken":"account-token"}'), Fixture::response($resources)]);

        $servers = $this->signIn($fixture)->finish(self::request(), ['pin' => '42'])->getValue()->servers;

        self::assertSame(
            [['Own Token', 'server-token']],
            array_map(static fn(SignInServer $server): array => [$server->name, $server->token], $servers),
        );
    }

    /** A shared server's private address may be another machine on this network, so only its certificate-checked name is offered. */
    public function testASharedServerOffersItsLocalAddressesSecureOnly(): void
    {
        $resources = json_encode([[
            'name' => 'Friend', 'provides' => 'server', 'owned' => false, 'accessToken' => 'shared-token', 'httpsRequired' => false,
            'connections' => [
                ['protocol' => 'https', 'address' => '192.168.1.10', 'port' => 32400, 'uri' => 'https://192-168-1-10.abc.plex.direct:32400', 'local' => true],
                ['protocol' => 'http', 'address' => '192.168.1.11', 'port' => 32400, 'uri' => 'http://192.168.1.11:32400', 'local' => true],
                ['protocol' => 'http', 'address' => '203.0.113.5', 'port' => 32400, 'uri' => 'http://203.0.113.5:32400', 'local' => false],
            ],
        ]], JSON_THROW_ON_ERROR);
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"authToken":"account-token"}'), Fixture::response($resources)]);

        $server = $this->signIn($fixture)->finish(self::request(), ['pin' => '42'])->getValue()->servers[0];

        self::assertEquals([
            new SignInAddress('192-168-1-10.abc.plex.direct', 32400, true, true),
            new SignInAddress('203.0.113.5', 32400, false, false),
        ], $server->addresses);
    }

    public function testAnExpiredPinIsAFailureThatSaysToSignInAgain(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"errors":[]}', 404)]);

        $result = $this->signIn($fixture)->finish(self::request(), ['pin' => '42']);

        self::assertSame([false, 'The Plex sign-in expired. Sign in with Plex again.'], [$result->isSuccess(), $result->getMessage()]);
    }

    public function testAStateWithoutAPinSendsNothing(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);

        $result = $this->signIn($fixture)->finish(self::request(), ['pin' => '../42']);

        self::assertSame([false, []], [$result->isSuccess(), $fixture->requests]);
    }

    /** The finish keeps the account's session for the save, which removes the earlier sign-in's device with it. */
    public function testFinishAnswersTheAccountSessionForTheSave(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response('{"authToken":"account-token"}'), Fixture::response('[]')]);

        $outcome = $this->signIn($fixture)->finish(self::request(), ['pin' => '42'])->getValue();

        self::assertInstanceOf(SignInOutcome::class, $outcome);
        self::assertSame('account-token', $outcome->accountSession);
    }

    /**
     * plex.tv lists the account's devices, and the one whose client identifier is the earlier
     * sign-in's is removed by its own id, whichever form plex.tv answers the list in.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deviceListings')]
    public function testRemoveDeviceRemovesTheDeviceOfTheEarlierSignInByItsId(string $listing): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($listing), Fixture::response('', 200)]);

        $result = $this->signIn($fixture)->removeDevice(self::request(), 'account-token', self::EARLIER_DEVICE);

        self::assertSame([true, true], [$result->isSuccess(), $result->isSuccess() ? $result->getValue() : null], $result->getMessage());
        self::assertSame(['request', 'GET', 'https://plex.tv/devices.xml'], array_slice($fixture->requests[0], 0, 3));
        self::assertSame(['request', 'DELETE', 'https://plex.tv/devices/731.xml'], array_slice($fixture->requests[1], 0, 3));
        foreach ($fixture->requests as $request) {
            self::assertIsArray($request[3]);
            self::assertContains('X-Plex-Token: account-token', $request[3]);
            self::assertNotContains('account-token', [$request[2]], 'The session never goes into an address.');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function deviceListings(): iterable
    {
        yield 'JSON' => [json_encode(['MediaContainer' => ['Device' => [
            ['id' => 12, 'name' => 'Tabularr', 'product' => 'Tabularr', 'clientIdentifier' => 'b' . str_repeat('0', 31)],
            ['id' => 731, 'name' => 'Tabularr', 'product' => 'Tabularr', 'clientIdentifier' => self::EARLIER_DEVICE],
        ]]], JSON_THROW_ON_ERROR)];
        yield 'XML' => ['<?xml version="1.0" encoding="UTF-8"?>' . "\n<MediaContainer publicAddress=\"203.0.113.9\">\n"
            . '  <Device name="Plex Web &gt; Chrome" product="Plex Web" clientIdentifier="b' . str_repeat('0', 31) . '" id="12" createdAt="1700000000"/>' . "\n"
            . '  <Device name="Tabularr" product="Tabularr" id="731" clientIdentifier="' . self::EARLIER_DEVICE . '" createdAt="1700000001">' . "\n"
            . '    <Connection uri="http://192.0.2.5:7676"/>' . "\n  </Device>\n</MediaContainer>"];
    }

    /**
     * Only a device's own id and client identifier name it. Text inside another value of the
     * tag, inside a comment, or inside a declaration names no device, so a list that holds the
     * earlier sign-in's client identifier only there removes nothing.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('listingsThatNameTheDeviceOnlyInsideOtherText')]
    public function testRemoveDeviceReadsADeviceOnlyFromItsOwnAttributes(string $listing): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($listing), Fixture::response('', 200)]);

        $result = $this->signIn($fixture)->removeDevice(self::request(), 'account-token', self::EARLIER_DEVICE);

        self::assertCount(1, $fixture->requests, 'Nothing is removed: ' . json_encode(array_map(static fn(array $request): array => array_slice($request, 0, 3), $fixture->requests)));
        self::assertNotSame([true, true], [$result->isSuccess(), $result->isSuccess() ? $result->getValue() : null]);
    }

    /** @return iterable<string, array{string}> */
    public static function listingsThatNameTheDeviceOnlyInsideOtherText(): iterable
    {
        $pair = 'id="999" clientIdentifier="' . self::EARLIER_DEVICE . '"';
        $other = 'id="12" clientIdentifier="b' . str_repeat('0', 31) . '"';
        yield 'a name in single quotes' => ["<MediaContainer><Device name='Phone " . $pair . "' " . $other . '/></MediaContainer>'];
        yield 'a name in single quotes that ends the tag early' => ["<MediaContainer><Device name='> <Device " . $pair . " x=' " . $other . '/></MediaContainer>'];
        yield 'a comment' => ['<MediaContainer><!-- <Device ' . $pair . '/> --><Device name="Phone" ' . $other . '/></MediaContainer>'];
        yield 'a character data section' => ['<MediaContainer><![CDATA[<Device ' . $pair . '/>]]><Device name="Phone" ' . $other . '/></MediaContainer>'];
        yield 'an entity declaration' => ['<!DOCTYPE MediaContainer [<!ENTITY d \'<Device ' . $pair . '/>\'><!ENTITY f SYSTEM "file:///etc/hostname">]>'
            . '<MediaContainer><Device name="&f;" ' . $other . '/></MediaContainer>'];
        yield 'an attribute of another name' => ['<MediaContainer><Device name="Phone" xid="999" data-clientIdentifier="' . self::EARLIER_DEVICE . '" ' . $other . '/></MediaContainer>'];
    }

    /** A value may hold a `>` or stand in single quotes, and the device is still read whole. */
    public function testRemoveDeviceReadsADeviceWhoseValuesHoldAnAngleBracketOrStandInSingleQuotes(): void
    {
        $listing = '<MediaContainer><Device name="TV > Living Room" product=\'Plex "for" TV\' id=\'731\' clientIdentifier = "' . self::EARLIER_DEVICE . '" /></MediaContainer>';
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($listing), Fixture::response('', 200)]);

        $result = $this->signIn($fixture)->removeDevice(self::request(), 'account-token', self::EARLIER_DEVICE);

        self::assertSame([true, true], [$result->isSuccess(), $result->isSuccess() ? $result->getValue() : null], $result->getMessage());
        self::assertSame('https://plex.tv/devices/731.xml', $fixture->requests[1][2]);
    }

    /**
     * A list far longer than any account's, and a tag far longer than any device's, are read
     * to their end in little time, and the device at the end is the one removed.
     */
    public function testRemoveDeviceReadsAVeryLongList(): void
    {
        $devices = '';
        for ($i = 1; $i <= 20000; $i++) {
            $devices .= '<Device name="Phone ' . $i . '" product="Plex for Android" id="' . $i . '" clientIdentifier="' . md5((string) $i) . 'x" createdAt="1700000000"/>' . "\n";
        }
        $listing = '<MediaContainer>' . $devices . '<Device name="' . str_repeat('a b=c \'d\' > ', 150000) . '" id="900001" clientIdentifier="' . self::EARLIER_DEVICE . '"/></MediaContainer>';
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($listing), Fixture::response('', 200)]);

        $started = microtime(true);
        $result = $this->signIn($fixture)->removeDevice(self::request(), 'account-token', self::EARLIER_DEVICE);

        self::assertSame([true, true], [$result->isSuccess(), $result->isSuccess() ? $result->getValue() : null], $result->getMessage());
        self::assertSame('https://plex.tv/devices/900001.xml', $fixture->requests[1][2]);
        self::assertLessThan(5.0, microtime(true) - $started, 'The list is ' . strlen($listing) . ' bytes long.');
    }

    /** A device the account does not list is not removed, and nothing more is sent. */
    public function testRemoveDeviceSendsNoDeletionForADeviceTheAccountDoesNotList(): void
    {
        $listing = '<MediaContainer><Device name="Tabularr" id="12" clientIdentifier="' . self::EARLIER_DEVICE . 'x"/><Device name="Tabularr" clientIdentifier="' . self::EARLIER_DEVICE . '"/></MediaContainer>';
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($listing)]);

        $result = $this->signIn($fixture)->removeDevice(self::request(), 'account-token', self::EARLIER_DEVICE);

        self::assertSame([true, false], [$result->isSuccess(), $result->getValue()]);
        self::assertCount(1, $fixture->requests, 'A device with no id, or another client identifier, is not one to remove.');
    }

    /** plex.tv refusing the list or the removal, or not answering, is a failure that names plex.tv. */
    public function testRemoveDeviceFailsWhenPlexTvRefusesOrDoesNotAnswer(): void
    {
        $listing = json_encode(['MediaContainer' => ['Device' => [['id' => 731, 'clientIdentifier' => self::EARLIER_DEVICE]]]], JSON_THROW_ON_ERROR);
        $cases = [
            'the list refused' => [[Fixture::response('{"error":"Unauthorized"}', 401)], 'plex.tv did not list the account\'s devices and answered HTTP 401.'],
            'the removal refused' => [[Fixture::response($listing), Fixture::response('', 503)], 'plex.tv did not remove the device and answered HTTP 503.'],
            'no answer' => [[Fixture::response('', 0, 'Operation timed out')], 'plex.tv did not answer at plex.tv; the request ran out of time.'],
            'an answer that is no list' => [[Fixture::response('<html>Bad gateway</html>')], 'plex.tv answered the list of the account\'s devices with something Tabularr cannot read.'],
        ];
        foreach ($cases as $case => [$responses, $message]) {
            $fixture = new Fixture(self::createStub(HttpClient::class), $responses);

            $result = $this->signIn($fixture)->removeDevice(self::request(), 'account-token', self::EARLIER_DEVICE);

            self::assertSame([false, ResultSubtype::DependencyFailure, $message], [$result->isSuccess(), $result->getSubtype(), $result->getMessage()], $case);
        }
    }

    public function testTheSignInNamesItselfAsTheDialogShowsIt(): void
    {
        $signIn = $this->signIn(new Fixture(self::createStub(HttpClient::class), [Fixture::response()]));

        self::assertSame([['plex'], 'Sign In with Plex', true, false], [$signIn->types(), $signIn->buttonLabel(), $signIn->returnsHere(), $signIn->needsAddress()]);
    }

    private function signIn(Fixture $fixture): PlexPinSignIn
    {
        return new PlexPinSignIn(new ConnectionHttp($fixture->http, $fixture->logger));
    }

    private static function request(): SignInRequest
    {
        return new SignInRequest('plex', '', '', self::RETURN_URL, 'client-1', 'Tabularr', '0.1.0');
    }
}
