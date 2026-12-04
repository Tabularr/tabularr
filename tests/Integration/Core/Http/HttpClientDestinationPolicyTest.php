<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Http;

use App\Config\Config;
use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\PortHolder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\RunsBuiltInServer;
use Tests\Support\Net\FixedPortSocketTable;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Real libcurl judges the address each redirect hop connects to, and a refused hop sends no
 * request byte.
 *
 * A listener stands in for this app's own port. The redirect server sends the request to it
 * by name, so only the hook on the connected address can refuse it. Where a test expects a
 * request to arrive, the stand-in is a built-in server that answers, so cURL ends on the answer
 * and the test allows 30 seconds that it never waits for, because a test process that gets no
 * processor time for a few seconds would meet a short time limit before the request was sent.
 */
final class HttpClientDestinationPolicyTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use BuildsDestinationPolicy;
    use CreatesTemporaryDirectories;
    use RunsBuiltInServer;

    /** @var resource|null */
    private $server = null;

    /** @var resource|null */
    private $answeringServer = null;

    private string $answeringRoot = '';

    /** @var resource|null */
    private $appPort = null;

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            $this->stopBuiltInServer($this->server);
        }
        if (is_resource($this->answeringServer)) {
            $this->stopBuiltInServer($this->answeringServer);
        }
        if (is_resource($this->appPort)) {
            fclose($this->appPort);
        }
        parent::tearDown();
    }

    public function testARedirectToThisAppsPortIsRefusedBeforeTheRequestIsSent(): void
    {
        [$redirectPort, $appPort] = $this->start();

        $response = $this->client($appPort)->get(
            'http://127.0.0.1:' . $redirectPort . '/r?to=' . rawurlencode('http://localhost:' . $appPort . '/secret'),
            ['X-Api-Key: sentinel'],
            ['follow_location' => true, 'connect_timeout' => 5, 'timeout' => 10, 'log_failure' => false],
        );

        self::assertFalse($response['ok']);
        self::assertSame(0, $response['status']);
        self::assertStringContainsString('port ' . $appPort . ', which is its own port on this computer.', (string) $response['error']);
        self::assertSame('', $this->bytesTheAppPortReceived());
    }

    public function testTheSameRedirectArrivesWhenTheAppIsCallingItself(): void
    {
        $appPort = $this->answer();
        [$redirectPort] = $this->start();

        $response = $this->client($appPort)->get(
            'http://127.0.0.1:' . $redirectPort . '/r?to=' . rawurlencode('http://localhost:' . $appPort . '/secret'),
            [],
            ['follow_location' => true, 'connect_timeout' => 30, 'timeout' => 30, 'log_failure' => false, 'this_app' => true],
        );

        self::assertSame(200, $response['status'], (string) $response['error']);
        self::assertStringStartsWith('GET /secret', $this->requestsTheAnsweringPortReceived());
    }

    /**
     * The idle memory release posts its token to the app's own port. While another program holds
     * that port, as during a restart, real cURL connects and then sends it nothing.
     *
     * The refusal comes at once, so the 30 seconds are never waited for. They are there because a
     * test process that gets no processor time for a few seconds would otherwise meet cURL's own
     * time limit before the check runs, and the answer would name the time limit instead.
     */
    public function testTheAppCallingItselfSendsItsTokenToNoOtherProgramOnItsPort(): void
    {
        $appPort = $this->listen();
        $holder = new PortHolder(new FixedPortSocketTable(FixedPortSocketTable::OTHER_PROGRAM));

        $responses = $this->client($appPort, $holder)->postConcurrent(
            'http://127.0.0.1:' . $appPort . '/ui/system/memory/idle-release',
            1,
            ['Authorization: Bearer sentinel'],
            ['only_if_idle_seconds' => 1800],
            ['connect_timeout' => 30, 'timeout' => 30, 'log_failure' => false, 'this_app' => true],
        );

        self::assertSame('', $this->bytesTheAppPortReceived());
        self::assertCount(1, $responses);
        self::assertFalse($responses[0]['ok']);
        self::assertStringContainsString('Another program holds port ' . $appPort, (string) $responses[0]['error']);
    }

    /**
     * The system's own table, read on this host, finds a process of this account holding the
     * port, which is how it finds the Server, and the call arrives.
     */
    public function testTheAppCallingItselfReachesThePortItsOwnAccountHolds(): void
    {
        $appPort = $this->answer();
        $holder = new PortHolder(PortHolder::tableForThisHost());

        $responses = $this->client($appPort, $holder)->postConcurrent(
            'http://127.0.0.1:' . $appPort . '/ui/system/memory/idle-release',
            1,
            ['Authorization: Bearer sentinel'],
            ['only_if_idle_seconds' => 1800],
            ['connect_timeout' => 30, 'timeout' => 30, 'log_failure' => false, 'this_app' => true],
        );

        self::assertCount(1, $responses);
        self::assertSame(200, $responses[0]['status'], (string) $responses[0]['error']);
        self::assertStringStartsWith('POST /ui/system/memory/idle-release', $this->requestsTheAnsweringPortReceived());
    }

    /** @return array{int, int} the redirect server's port and the stand-in app port */
    private function start(): array
    {
        $appPort = $this->listen();
        $directory = $this->createTemporaryDirectory('destination-policy');

        [$this->server, $redirectPort] = $this->startBuiltInServer($directory, dirname(__DIR__, 3) . '/Support/Http/redirect_router.php');
        fclose($this->connect($redirectPort));

        return [$redirectPort, $appPort];
    }

    /** Starts the built-in server that stands in for this app's own port and answers, and returns its port. */
    private function answer(): int
    {
        $this->answeringRoot = $this->createTemporaryDirectory('destination-policy-answer');
        [$this->answeringServer, $port] = $this->startBuiltInServer($this->answeringRoot, dirname(__DIR__, 3) . '/Support/Http/answer_router.php');
        fclose($this->connect($port));

        return $port;
    }

    /** The request lines the answering stand-in wrote, one per request. */
    private function requestsTheAnsweringPortReceived(): string
    {
        $file = $this->answeringRoot . '/received.txt';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    /** Opens the listener that stands in for this app's own port, and answers its port. */
    private function listen(): int
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($listener, $errstr ?? '');
        $this->appPort = $listener;
        $name = (string) stream_socket_get_name($listener, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /** What the stand-in app port was sent, read from the connection cURL left in its backlog. */
    private function bytesTheAppPortReceived(): string
    {
        self::assertIsResource($this->appPort);
        $connection = @stream_socket_accept($this->appPort, 1.0);
        if ($connection === false) {
            return '';
        }
        stream_set_timeout($connection, 1);
        $bytes = (string) fread($connection, 4096);
        fclose($connection);

        return $bytes;
    }

    private function client(int $appPort, ?PortHolder $holder = null): HttpClient
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);

        return new HttpClient(self::createStub(LoggerInterface::class), new TlsVerificationPolicy($config), self::destinationPolicy($appPort, [], $holder));
    }
}
