<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Http;

use App\Config\Config;
use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\PortHolder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\RunsBuiltInServer;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A preview's client opens no connection, so a stand-in service accepts nothing.
 *
 * The listener never answers. A connection waiting in its backlog is what a request leaves,
 * which the first test shows.
 */
final class HttpClientOutboundSwitchTest extends TestCase
{
    use BuildsDestinationPolicy;
    use CreatesTemporaryDirectories;
    use RunsBuiltInServer;

    private const string SWITCH = 'APP_DISABLE_OUTBOUND_REQUESTS';
    private const string STAND_INS = 'APP_STAND_IN_SERVICES';

    private const array OPTIONS = ['connect_timeout' => 2, 'timeout' => 1, 'log_failure' => false];

    /** @var resource */
    private $service;

    private int $port = 0;

    protected function setUp(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($listener, $errstr ?? '');
        $this->service = $listener;
        $name = (string) stream_socket_get_name($listener, false);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    protected function tearDown(): void
    {
        putenv(self::SWITCH);
        putenv(self::STAND_INS);
        fclose($this->service);
        parent::tearDown();
    }

    /** @return array<string, array{\Closure(HttpClient, string): array<array-key, mixed>}> */
    public static function senders(): array
    {
        return [
            'get'            => [static fn(HttpClient $client, string $url): array => $client->get($url, ['X-Api-Key: sentinel'], self::OPTIONS)],
            'post'           => [static fn(HttpClient $client, string $url): array => $client->post($url, [], ['a' => 1], self::OPTIONS)],
            'head'           => [static fn(HttpClient $client, string $url): array => $client->head($url, [], self::OPTIONS)],
            'streamed get'   => [static fn(HttpClient $client, string $url): array => $client->getToStream($url, self::sink(), [], self::OPTIONS)],
            'concurrent get' => [static fn(HttpClient $client, string $url): array => $client->getConcurrent([$url], [], self::OPTIONS)[0]],
            'post copies'    => [static fn(HttpClient $client, string $url): array => $client->postConcurrent($url, 1, [], [], self::OPTIONS)[0]],
            'pinned https'   => [static fn(HttpClient $client, string $url): array => $client->get(str_replace('http:', 'https:', $url), [], [...self::OPTIONS, 'secure_transport' => true])],
            'the app itself' => [static fn(HttpClient $client, string $url): array => $client->get($url, [], [...self::OPTIONS, 'this_app' => true])],
        ];
    }

    public function testARequestConnectsWhileTheSwitchIsUnset(): void
    {
        // The test harness sets the switch for every test, so this test takes it out.
        putenv(self::SWITCH);

        $this->client()->get($this->url(), [], self::OPTIONS);

        self::assertTrue($this->serviceWasConnectedTo());
    }

    /** @param \Closure(HttpClient, string): array<array-key, mixed> $send */
    #[DataProvider('senders')]
    public function testNoWayOfSendingConnectsWhileTheSwitchIsSet(\Closure $send): void
    {
        putenv(self::SWITCH . '=1');

        $response = $send($this->client(), $this->url());

        self::assertFalse($response['ok']);
        self::assertSame(0, $response['status']);
        self::assertSame(CURLE_OK, $response['errno'], 'A refusal says nothing about whether the service is up.');
        self::assertSame('This server sends no requests, because ' . self::SWITCH . ' is set.', $response['error']);
        self::assertFalse($this->serviceWasConnectedTo());
    }

    /** The icon catalogs are fixed public hosts, and an icon a preview could not fetch would be cached as missing. */
    public function testAPublicCatalogIsStillReached(): void
    {
        putenv(self::SWITCH . '=1');

        $this->client()->get($this->url(), [], [...self::OPTIONS, 'public_catalog' => true]);

        self::assertTrue($this->serviceWasConnectedTo());
    }

    public function testAListedStandInIsReachedAndNoOtherPortIs(): void
    {
        putenv(self::SWITCH . '=1');
        putenv(self::STAND_INS . '=127.0.0.1:1,127.0.0.1:' . $this->port);

        $this->client()->get($this->url(), [], self::OPTIONS);
        self::assertTrue($this->serviceWasConnectedTo());

        putenv(self::STAND_INS . '=127.0.0.1:' . ($this->port + 1));
        $this->client()->get($this->url(), [], self::OPTIONS);
        self::assertFalse($this->serviceWasConnectedTo());

        putenv(self::STAND_INS . '=localhost:' . $this->port);
        $this->client()->get(str_replace('127.0.0.1', 'localhost', $this->url()), [], self::OPTIONS);
        self::assertFalse($this->serviceWasConnectedTo(), 'A name is never a stand-in, because it could resolve elsewhere.');
    }

    /** A stand-in that redirects leads nowhere else. The hop is refused before its request is sent. */
    public function testARedirectFromAStandInToAnotherServiceIsRefused(): void
    {
        [$server, $redirectPort] = $this->startBuiltInServer($this->createTemporaryDirectory('stand-in'), dirname(__DIR__, 3) . '/Support/Http/redirect_router.php');
        fclose($this->connect($redirectPort));
        putenv(self::SWITCH . '=1');
        putenv(self::STAND_INS . '=127.0.0.1:' . $redirectPort);

        try {
            $response = $this->client()->get(
                'http://127.0.0.1:' . $redirectPort . '/r?to=' . rawurlencode($this->url()),
                [],
                // The app's own limits. The second in OPTIONS is for a listener that never answers, and a
                // busy machine takes longer over a stand-in's answer.
                ['follow_location' => true, 'log_failure' => false],
            );
        } finally {
            $this->stopBuiltInServer($server);
        }

        self::assertFalse($response['ok']);
        self::assertSame('This server sends no requests, because ' . self::SWITCH . ' is set.', $response['error']);
        self::assertSame('', $this->bytesTheServiceReceived());
    }

    /** What the service was sent on the connection cURL opened and then aborted. */
    private function bytesTheServiceReceived(): string
    {
        $connection = @stream_socket_accept($this->service, 1.0);
        if ($connection === false) {
            return '';
        }
        stream_set_timeout($connection, 1);
        $bytes = (string) fread($connection, 4096);
        fclose($connection);

        return $bytes;
    }

    private function url(): string
    {
        return 'http://127.0.0.1:' . $this->port . '/api/v3/system/status';
    }

    private function serviceWasConnectedTo(): bool
    {
        $connection = @stream_socket_accept($this->service, 0.3);
        if ($connection === false) {
            return false;
        }
        fclose($connection);

        return true;
    }

    /** @return resource */
    private static function sink()
    {
        $sink = fopen('php://temp', 'w+b');
        self::assertIsResource($sink);

        return $sink;
    }

    private function client(): HttpClient
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);

        return new HttpClient(
            self::createStub(LoggerInterface::class),
            new TlsVerificationPolicy($config),
            self::destinationPolicy(1, [], new PortHolder(PortHolder::tableForThisHost())),
        );
    }
}
