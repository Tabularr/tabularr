<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Core\Http\EnvironmentProxy;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\FakeCurlHttpClient;
use Tests\Support\Http\ScriptedTlsPolicy;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;

/**
 * Every request {@see \App\Core\Http\HttpClient} sends carries the destination check, and a
 * refused hop comes back as a failure with status 0 that names the address and the reason.
 */
final class HttpClientDestinationTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use BuildsDestinationPolicy;

    private const string METADATA_REFUSAL = 'Tabularr sends no request to 169.254.169.254, which is a cloud metadata address.';

    private function client(): FakeCurlHttpClient
    {
        return new FakeCurlHttpClient(new SpyLogger(), new ScriptedTlsPolicy(true), self::destinationPolicy(7676));
    }

    public function testEveryHandleCarriesTheHook(): void
    {
        $client = $this->client();

        $client->get('https://sonarr.example/api/v3/system/status');
        self::assertTrue($client->wasSet(CURLOPT_PREREQFUNCTION));

        $sink = fopen('php://temp', 'w+b');
        self::assertIsResource($sink);
        $streamed = $this->client();
        $streamed->getToStream('https://sonarr.example/api/v3/series', $sink);
        self::assertTrue($streamed->wasSet(CURLOPT_PREREQFUNCTION));
    }

    public function testARedirectHopToARefusedAddressFailsWithTheRefusal(): void
    {
        $client = $this->client();
        $client->connectedTo = [['192.168.1.10', 8989], ['169.254.169.254', 80]];
        $client->status = 302;
        $client->body = 'redirect body';

        $response = $client->get('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [], ['follow_location' => true]);

        self::assertTrue($client->abortedByPrereq);
        self::assertFalse($response['ok']);
        self::assertSame(0, $response['status']);
        self::assertSame('', $response['body']);
        self::assertSame(self::METADATA_REFUSAL, $response['error']);
    }

    public function testAStreamedRequestReportsTheRefusalToo(): void
    {
        $client = $this->client();
        $client->connectedTo = [['169.254.169.254', 80]];
        $client->status = 200;
        $sink = fopen('php://temp', 'w+b');
        self::assertIsResource($sink);

        $response = $client->getToStream('http://imds.example/latest/meta-data/', $sink);

        self::assertFalse($response['ok']);
        self::assertSame(0, $response['status']);
        self::assertSame(self::METADATA_REFUSAL, $response['error']);
    }

    public function testAnAddressLiteralIsRefusedWithoutAConnection(): void
    {
        $client = $this->client();

        $response = $client->post('http://169.254.169.254/latest/api/token', [], ['x' => 1]);

        self::assertSame(0, $client->executeCount);
        self::assertFalse($response['ok']);
        self::assertSame(self::METADATA_REFUSAL, $response['error']);
    }

    public function testTheAppsOwnPortIsRefusedUnlessTheCallerIsTheApp(): void
    {
        $refused = $this->client();
        $refused->connectedTo = [['127.0.0.1', 7676]];
        $response = $refused->get('http://localhost:7676/api/health');
        self::assertSame('Tabularr sends no request to 127.0.0.1 port 7676, which is its own port on this computer.', $response['error']);

        $itself = $this->client();
        $itself->connectedTo = [['127.0.0.1', 7676]];
        $itself->body = '{"ok":true}';
        $response = $itself->get('http://localhost:7676/ui/system/memory/idle-release', [], ['this_app' => true]);
        self::assertTrue($response['ok']);
        self::assertFalse($itself->abortedByPrereq);
    }

    public function testAnAllowedHopIsAnOrdinaryAnswer(): void
    {
        $client = $this->client();
        $client->connectedTo = [['127.0.0.1', 8989]];
        $client->body = '{"version":"4.0"}';

        $response = $client->get('http://localhost:8989/api/v3/system/status');

        self::assertTrue($response['ok']);
        self::assertSame(200, $response['status']);
        self::assertNull($response['error']);
    }
    /**
     * @param array<string, string> $environment
     * @param array<string, list<string>> $names
     */
    private static function proxy(array $environment, array $names): EnvironmentProxy
    {
        return new EnvironmentProxy($environment, static fn(string $host): array => $names[$host] ?? []);
    }

    public function testBehindAProxyTheRequestsOwnHostIsJudged(): void
    {
        $client = $this->client();
        $client->proxy = self::proxy(['http_proxy' => 'http://192.168.1.2:3128'], ['imds.example' => ['169.254.169.254']]);
        $client->connectedTo = [['192.168.1.2', 3128]];

        $response = $client->get('http://imds.example/latest/meta-data/');

        self::assertTrue($client->abortedByPrereq);
        self::assertSame(self::METADATA_REFUSAL, $response['error']);
    }

    public function testBehindAProxyARedirectHopsHostIsJudged(): void
    {
        $client = $this->client();
        $client->proxy = self::proxy(['all_proxy' => 'http://192.168.1.2:3128'], ['sonarr.lan' => ['192.168.1.10'], 'imds.example' => ['203.0.113.7', '169.254.169.254']]);
        $client->connectedTo = [['192.168.1.2', 3128], ['192.168.1.2', 3128, 'http://imds.example/latest/meta-data/']];

        $response = $client->get('http://sonarr.lan:8989/MediaCover/1/poster.jpg', [], ['follow_location' => true]);

        self::assertTrue($client->abortedByPrereq);
        self::assertSame(self::METADATA_REFUSAL, $response['error']);
    }

    public function testBehindAProxyAHostThisComputerCannotLookUpIsRefused(): void
    {
        $client = $this->client();
        $client->proxy = self::proxy(['https_proxy' => 'http://192.168.1.2:3128'], []);
        $client->connectedTo = [['192.168.1.2', 3128]];

        $response = $client->get('https://only-the-proxy-knows.example/feed.json');

        self::assertTrue($client->abortedByPrereq);
        self::assertSame('Tabularr sends no request through a proxy to only-the-proxy-knows.example, because this computer cannot look up the name to check where it leads.', $response['error']);
    }

    public function testBehindAProxyTheAppsOwnPortOnThisComputerIsRefused(): void
    {
        $client = $this->client();
        $client->proxy = self::proxy(['all_proxy' => 'http://192.168.1.2:3128'], ['tabularr.lan' => ['127.0.0.1']]);
        $client->connectedTo = [['192.168.1.2', 3128]];

        $response = $client->get('http://tabularr.lan:7676/api/v1/status');

        self::assertTrue($client->abortedByPrereq);
        self::assertSame('Tabularr sends no request to 127.0.0.1 port 7676, which is its own port on this computer.', $response['error']);
    }

    public function testALoopbackRequestIsKeptOffTheProxyAndNotLookedUp(): void
    {
        $client = $this->client();
        $client->proxy = self::proxy(['all_proxy' => 'http://192.168.1.2:3128'], []);
        $client->connectedTo = [['127.0.0.1', 8989]];

        $response = $client->get('http://localhost:8989/api/v3/system/status');

        self::assertFalse($client->abortedByPrereq);
        self::assertTrue($response['ok']);
        self::assertSame('', $client->option(CURLOPT_PROXY));
    }

    public function testAHostTheProxyIsToldToSkipIsNotLookedUp(): void
    {
        $client = $this->client();
        $client->proxy = self::proxy(['all_proxy' => 'http://192.168.1.2:3128', 'no_proxy' => 'sonarr.lan'], []);
        $client->connectedTo = [['192.168.1.10', 8989]];

        $response = $client->get('http://sonarr.lan:8989/api/v3/system/status');

        self::assertFalse($client->abortedByPrereq);
        self::assertTrue($response['ok']);
    }
}
