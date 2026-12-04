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

/**
 * Every kind of request says whether the service accepted the connection, so a request that ran
 * out of time tells a person whether the address was wrong or the program behind it never
 * answered. A connection's Test button says which of the two happened.
 *
 * The listener never accepts in code and never answers. The system completes the connection
 * for a listener with room in its backlog, which is what an address that accepts a connection
 * and never answers does.
 */
final class HttpClientConnectedTest extends TestCase
{
    use BuildsDestinationPolicy;

    private const array OPTIONS = ['connect_timeout' => 2, 'timeout' => 1, 'log_failure' => false];

    /** @var resource */
    private $service;

    private int $port = 0;

    private string|false $outboundSwitch = false;

    private const string SWITCH = 'APP_DISABLE_OUTBOUND_REQUESTS';

    protected function setUp(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($listener, $errstr ?? '');
        $this->service = $listener;
        $name = (string) stream_socket_get_name($listener, false);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
        // The test harness holds outbound requests off, and these go to the test's own
        // listener, so the switch is out for the test and back as it was afterward.
        $this->outboundSwitch = getenv(self::SWITCH);
        putenv(self::SWITCH);
    }

    protected function tearDown(): void
    {
        putenv($this->outboundSwitch === false ? self::SWITCH : self::SWITCH . '=' . $this->outboundSwitch);
        fclose($this->service);
        parent::tearDown();
    }

    /** @return array<string, array{\Closure(HttpClient, string): array<array-key, mixed>}> */
    public static function senders(): array
    {
        return [
            'get'            => [static fn(HttpClient $client, string $url): array => $client->get($url, [], self::OPTIONS)],
            'request'        => [static fn(HttpClient $client, string $url): array => $client->request('GET', $url, [], null, self::OPTIONS)],
            'post'           => [static fn(HttpClient $client, string $url): array => $client->post($url, [], ['a' => 1], self::OPTIONS)],
            'head'           => [static fn(HttpClient $client, string $url): array => $client->head($url, [], self::OPTIONS)],
            'concurrent get' => [static fn(HttpClient $client, string $url): array => $client->getConcurrent([$url], [], self::OPTIONS)[0]],
        ];
    }

    /** @param \Closure(HttpClient, string): array<array-key, mixed> $send */
    #[DataProvider('senders')]
    public function testARequestThatTimesOutOnAnAcceptedConnectionSaysItWasConnected(\Closure $send): void
    {
        $response = $send($this->client(), 'http://127.0.0.1:' . $this->port . '/api/v3/system/status');

        self::assertSame(
            ['errno' => CURLE_OPERATION_TIMEDOUT, 'connected' => true],
            ['errno' => $response['errno'] ?? null, 'connected' => $response['connected'] ?? null],
        );
    }

    /** @param \Closure(HttpClient, string): array<array-key, mixed> $send */
    #[DataProvider('senders')]
    public function testARequestToAPortNothingListensOnSaysItWasNotConnected(\Closure $send): void
    {
        $closed = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($closed, $errstr ?? '');
        $name = (string) stream_socket_get_name($closed, false);
        fclose($closed);

        $response = $send($this->client(), 'http://' . $name . '/api/v3/system/status');

        self::assertFalse($response['connected'] ?? null);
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
