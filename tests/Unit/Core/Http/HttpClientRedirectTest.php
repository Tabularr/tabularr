<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Core\Http\EnvironmentProxy;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\FakeCurlHttpClient;
use Tests\Support\Http\ScriptedTlsPolicy;
use Tests\Support\Logging\SpyLogger;

/**
 * A request's headers stay on the server it was addressed to. A GET or a HEAD that a redirect
 * sends to another server goes on to it without them, and any other method stops there.
 */
final class HttpClientRedirectTest extends TestCase
{
    use BuildsDestinationPolicy;

    private const string KEY = 'X-Api-Key: sentinel-key';

    private function client(): FakeCurlHttpClient
    {
        $client = new FakeCurlHttpClient(new SpyLogger(), new ScriptedTlsPolicy(true), self::destinationPolicy(7676));
        $client->body = 'image bytes';

        return $client;
    }

    public function testAGetSentToAnotherServerGoesOnWithoutItsHeaders(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.10', 8989], ['192.168.1.99', 80, 'http://elsewhere.lan/poster.jpg']];

        $response = $client->get('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame(2, $client->executeCount);
        self::assertSame([self::KEY], $client->headersSent[0]);
        self::assertSame([], $client->headersSent[1]);
        self::assertSame('http://elsewhere.lan/poster.jpg', $client->handleUrl);
        self::assertTrue($response['ok']);
    }

    public function testAHeadSentToAnotherServerGoesOnWithoutItsHeaders(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.10', 8989], ['192.168.1.99', 80, 'http://elsewhere.lan/poster.jpg']];

        $client->head('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame([[self::KEY], []], $client->headersSent);
    }

    public function testAWriteSentToAnotherServerStopsThere(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.20', 8096], ['192.168.1.99', 80, 'http://elsewhere.lan/Library/Media/Updated']];

        $response = $client->request('POST', 'http://jellyfin.lan:8096/Library/Media/Updated', [self::KEY], ['Updates' => []], ['follow_location' => true]);

        self::assertSame(1, $client->executeCount);
        self::assertFalse($response['ok']);
        self::assertSame(0, $response['status']);
        self::assertSame('The server sent the request on to another server, and Tabularr does not send it there.', $response['error']);
    }

    public function testAStreamedGetSentToAnotherServerGoesOnWithoutItsHeaders(): void
    {
        $client = $this->client();
        $client->connectedTo = [['203.0.113.10', 443], ['203.0.113.99', 443, 'https://cdn.example/feed.json']];
        $sink = fopen('php://memory', 'w+b');
        self::assertIsResource($sink);

        $response = $client->getToStream('https://updates.example/feed.json', $sink, ['Accept: application/json'], ['follow_location' => true]);

        self::assertSame(2, $client->executeCount);
        self::assertSame([['Accept: application/json'], []], $client->headersSent);
        self::assertSame('https://cdn.example/feed.json', $client->handleUrl);
        self::assertTrue($response['ok']);
        self::assertNull($response['error']);
    }

    public function testABodySentToAnotherServerStopsThereWithoutHeadersOfItsOwn(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.20', 8096], ['192.168.1.99', 80, 'http://elsewhere.lan/login']];

        $response = $client->request('POST', 'http://service.lan:8096/login', [], ['key' => 'sentinel'], ['follow_location' => true]);

        self::assertSame(1, $client->executeCount);
        self::assertFalse($response['ok']);
        self::assertSame('The server sent the request on to another server, and Tabularr does not send it there.', $response['error']);
    }

    public function testTheSameHostNameOnAnotherAddressKeepsTheHeaders(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.10', 8989], ['192.168.1.11', 8989, 'http://sonarr.lan:8989/api/v3/MediaCover/1/poster.jpg']];

        $client->get('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame([[self::KEY]], $client->headersSent);
    }

    public function testTheSameHostNameOnAnotherPortIsAnotherServer(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.10', 8989], ['192.168.1.10', 9999, 'http://sonarr.lan:9999/poster.jpg']];

        $client->get('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame([[self::KEY], []], $client->headersSent);
    }

    public function testAnUpgradeFromHttpToHttpsOnTheSameNameKeepsTheHeaders(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.20', 80], ['192.168.1.21', 443, 'https://jellyfin.example/Items/1/Images/Primary']];

        $client->get('http://jellyfin.example/Items/1/Images/Primary', [self::KEY], ['follow_location' => true]);

        self::assertSame([[self::KEY]], $client->headersSent);
    }

    public function testTheSameAddressAndPortUnderAnotherNameKeepsTheHeaders(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.30', 32400], ['192.168.1.30', 32400, 'https://192-168-1-30.abc.plex.direct:32400/library/sections']];

        $client->get('http://192.168.1.30:32400/library/sections', ['X-Plex-Token: sentinel'], ['follow_location' => true]);

        self::assertSame([['X-Plex-Token: sentinel']], $client->headersSent);
    }

    public function testADropFromHttpsToHttpIsAnotherServer(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.20', 443], ['192.168.1.20', 443, 'http://jellyfin.example/Items/1/Images/Primary']];

        $client->get('https://jellyfin.example/Items/1/Images/Primary', [self::KEY], ['follow_location' => true]);

        self::assertSame([[self::KEY], []], $client->headersSent);
    }

    public function testARequestWithoutHeadersFollowsAnywhereThePolicyAllows(): void
    {
        $client = $this->client();
        $client->connectedTo = [['203.0.113.10', 443], ['203.0.113.99', 443, 'https://cdn.example/feed.json']];

        $response = $client->get('https://updates.example/feed.json', [], ['follow_location' => true]);

        self::assertSame(1, $client->executeCount);
        self::assertTrue($response['ok']);
    }

    public function testTheSentOnRequestStillMeetsTheDestinationPolicy(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.10', 8989], ['169.254.169.254', 80, 'http://169.254.169.254/latest/meta-data/']];

        $response = $client->get('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame(1, $client->executeCount);
        self::assertSame('Tabularr sends no request to 169.254.169.254, which is a cloud metadata address.', $response['error']);
    }
    /**
     * A proxy from the environment that carries every request, and the names this computer
     * resolves, so each hop connects to the proxy's address.
     *
     * @param array<string, list<string>> $names
     */
    private static function behindAProxy(array $names): EnvironmentProxy
    {
        return new EnvironmentProxy(['all_proxy' => 'http://192.168.1.2:3128'], static fn(string $host): array => $names[$host] ?? []);
    }

    public function testBehindAProxyARedirectToAnotherHostGoesOnWithoutTheHeaders(): void
    {
        $client = $this->client();
        $client->proxy = self::behindAProxy(['sonarr.lan' => ['192.168.1.10'], 'elsewhere.example' => ['203.0.113.99']]);
        $client->connectedTo = [['192.168.1.2', 3128], ['192.168.1.2', 3128, 'http://elsewhere.example:8989/poster.jpg']];

        $response = $client->get('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame([[self::KEY], []], $client->headersSent);
        self::assertSame('http://elsewhere.example:8989/poster.jpg', $client->handleUrl);
        self::assertTrue($response['ok']);
    }

    public function testBehindAProxyAPlexDirectNameForTheSameAddressKeepsTheToken(): void
    {
        $client = $this->client();
        $client->proxy = self::behindAProxy(['192-168-1-30.abc.plex.direct' => ['192.168.1.30']]);
        $client->connectedTo = [['192.168.1.2', 3128], ['192.168.1.2', 3128, 'https://192-168-1-30.abc.plex.direct:32400/library/sections']];

        $client->get('http://192.168.1.30:32400/library/sections', ['X-Plex-Token: sentinel'], ['follow_location' => true]);

        self::assertSame([['X-Plex-Token: sentinel']], $client->headersSent);
    }

    public function testBehindAProxyANameThisComputerResolvesToTheFirstAddressIsAnotherServer(): void
    {
        $client = $this->client();
        $client->proxy = self::behindAProxy(['split.example' => ['192.168.1.10']]);
        $client->connectedTo = [['192.168.1.2', 3128], ['192.168.1.2', 3128, 'http://split.example:8989/poster.jpg']];

        $client->get('http://192.168.1.10:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame([[self::KEY], []], $client->headersSent);
        self::assertSame('http://split.example:8989/poster.jpg', $client->handleUrl);
    }

    public function testBehindAProxyANameHoldingTheFirstAddressAmongOthersIsAnotherServer(): void
    {
        $client = $this->client();
        $client->proxy = self::behindAProxy(['sonarr.lan' => ['192.168.1.10'], 'pool.example' => ['192.168.1.10', '192.168.1.99']]);
        $client->connectedTo = [['192.168.1.2', 3128], ['192.168.1.2', 3128, 'http://pool.example:8989/poster.jpg']];

        $client->get('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame([[self::KEY], []], $client->headersSent);
    }

    public function testBehindAProxyAPlexDirectNameForAnotherAddressIsAnotherServer(): void
    {
        $client = $this->client();
        $client->proxy = self::behindAProxy(['192-168-1-31.abc.plex.direct' => ['192.168.1.31']]);
        $client->connectedTo = [['192.168.1.2', 3128], ['192.168.1.2', 3128, 'https://192-168-1-31.abc.plex.direct:32400/library/sections']];

        $client->get('http://192.168.1.30:32400/library/sections', ['X-Plex-Token: sentinel'], ['follow_location' => true]);

        self::assertSame([['X-Plex-Token: sentinel'], []], $client->headersSent);
    }

    public function testBehindAProxyAPlexDirectNameOnAnotherPortIsAnotherServer(): void
    {
        $client = $this->client();
        $client->proxy = self::behindAProxy(['192-168-1-30.abc.plex.direct' => ['192.168.1.30']]);
        $client->connectedTo = [['192.168.1.2', 3128], ['192.168.1.2', 3128, 'https://192-168-1-30.abc.plex.direct:32401/library/sections']];

        $client->get('http://192.168.1.30:32400/library/sections', ['X-Plex-Token: sentinel'], ['follow_location' => true]);

        self::assertSame([['X-Plex-Token: sentinel'], []], $client->headersSent);
    }

    public function testBehindAProxyAPlexDirectNameIsNotMatchedThroughTheFirstNamesLookup(): void
    {
        $client = $this->client();
        $client->proxy = self::behindAProxy(['plex.lan' => ['192.168.1.30'], '192-168-1-30.abc.plex.direct' => ['192.168.1.30']]);
        $client->connectedTo = [['192.168.1.2', 3128], ['192.168.1.2', 3128, 'https://192-168-1-30.abc.plex.direct:32400/library/sections']];

        $client->get('http://plex.lan:32400/library/sections', ['X-Plex-Token: sentinel'], ['follow_location' => true]);

        self::assertSame([['X-Plex-Token: sentinel'], []], $client->headersSent);
    }

    public function testBehindAProxyOnePlexDirectNameToAnotherForTheSameAddressKeepsTheToken(): void
    {
        $client = $this->client();
        $client->proxy = self::behindAProxy(['192-168-1-30.abc.plex.direct' => ['192.168.1.30'], '192-168-1-30.def.plex.direct' => ['192.168.1.30']]);
        $client->connectedTo = [['192.168.1.2', 3128], ['192.168.1.2', 3128, 'https://192-168-1-30.def.plex.direct:32400/library/sections']];

        $client->get('https://192-168-1-30.abc.plex.direct:32400/library/sections', ['X-Plex-Token: sentinel'], ['follow_location' => true]);

        self::assertSame([['X-Plex-Token: sentinel']], $client->headersSent);
    }

    public function testWithoutAProxyANameThatConnectsToTheFirstAddressKeepsTheHeaders(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.10', 8989], ['192.168.1.10', 8989, 'http://split.example:8989/poster.jpg']];

        $client->get('http://192.168.1.10:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame([[self::KEY]], $client->headersSent);
    }

    public function testBehindAProxyTheSameAddressOnAnotherPortIsAnotherServer(): void
    {
        $client = $this->client();
        $client->proxy = self::behindAProxy(['sonarr.lan' => ['192.168.1.10'], 'alias.lan' => ['192.168.1.10']]);
        $client->connectedTo = [['192.168.1.2', 3128], ['192.168.1.2', 3128, 'http://alias.lan:9999/poster.jpg']];

        $client->get('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame([[self::KEY], []], $client->headersSent);
    }

    public function testAHostTheProxyIsToldToSkipIsJudgedOnTheAddressItConnectedTo(): void
    {
        $client = $this->client();
        $client->proxy = new EnvironmentProxy(['all_proxy' => 'http://192.168.1.2:3128', 'no_proxy' => '.lan'], static fn(string $_host): array => []);
        $client->connectedTo = [['192.168.1.30', 32400], ['192.168.1.30', 32400, 'http://media.lan:32400/library/sections']];

        $client->get('http://plex.lan:32400/library/sections', ['X-Plex-Token: sentinel'], ['follow_location' => true]);

        self::assertSame([['X-Plex-Token: sentinel']], $client->headersSent);
    }

    /** @return list<mixed> every value written for the redirect limit, one per handle */
    private static function redirectLimits(FakeCurlHttpClient $client): array
    {
        return array_values(array_map(
            static fn(array $write): mixed => $write[1],
            array_filter($client->optionWrites, static fn(array $write): bool => $write[0] === CURLOPT_MAXREDIRS),
        ));
    }

    public function testARequestSentOnToAnotherServerFollowsOnlyWhatTheFirstChainLeft(): void
    {
        $client = $this->client();
        $client->connectedTo = [
            ['192.168.1.10', 8989],
            ['192.168.1.10', 8989, 'http://sonarr.lan:8989/api/v3/MediaCover/1/poster.jpg'],
            ['192.168.1.99', 80, 'http://elsewhere.lan/poster.jpg'],
        ];

        $client->get('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame(2, $client->executeCount);
        self::assertSame([10, 8], self::redirectLimits($client));
    }

    public function testAStreamedRequestSentOnToAnotherServerFollowsOnlyWhatTheFirstChainLeft(): void
    {
        $client = $this->client();
        $client->connectedTo = [['203.0.113.10', 443], ['203.0.113.99', 443, 'https://cdn.example/feed.json']];
        $sink = fopen('php://memory', 'w+b');
        self::assertIsResource($sink);

        $client->getToStream('https://updates.example/feed.json', $sink, ['Accept: application/json'], ['follow_location' => true]);

        self::assertSame([10, 9], self::redirectLimits($client));
    }

    public function testAChainThatSpentEveryRedirectSendsTheRequestOnWithNoneLeft(): void
    {
        $client = $this->client();
        $client->connectedTo = array_merge(
            [['192.168.1.10', 8989]],
            array_fill(0, 9, ['192.168.1.10', 8989, 'http://sonarr.lan:8989/next']),
            [['192.168.1.99', 80, 'http://elsewhere.lan/poster.jpg']],
        );

        $client->get('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [self::KEY], ['follow_location' => true]);

        self::assertSame([10, 0], self::redirectLimits($client));
    }
}
