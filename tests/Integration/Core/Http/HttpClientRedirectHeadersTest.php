<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Http;

use App\Config\Config;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\Detection\ConnectionDetection;
use App\Connections\Registry\Detection\ConnectionDetector;
use App\Connections\Registry\Detection\ConnectionDetectorRegistry;
use App\Connections\Registry\Detection\DetectionProbe;
use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\RunsBuiltInServer;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Real libcurl carries a request's headers only to the server it was addressed to.
 *
 * The redirect server sends the request to a receiver on another port under another name, which
 * is another server, and the receiver records what arrived.
 */
final class HttpClientRedirectHeadersTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use BuildsDestinationPolicy;
    use CreatesTemporaryDirectories;
    use RunsBuiltInServer;

    /** @var resource|null */
    private $redirector = null;

    /** @var resource|null */
    private $receiver = null;

    private string $directory = '';

    protected function tearDown(): void
    {
        if (is_resource($this->redirector)) {
            $this->stopBuiltInServer($this->redirector);
        }
        if (is_resource($this->receiver)) {
            proc_terminate($this->receiver);
            proc_close($this->receiver);
        }
        parent::tearDown();
    }

    public function testAGetRedirectedToAnotherServerArrivesWithoutTheKey(): void
    {
        [$redirectPort, $receiverPort] = $this->start();

        $response = $this->client()->get(
            'http://127.0.0.1:' . $redirectPort . '/r?to=' . rawurlencode('http://localhost:' . $receiverPort . '/poster.jpg'),
            ['X-Api-Key: sentinel-key'],
            ['follow_location' => true, 'connect_timeout' => 5, 'timeout' => 10],
        );

        self::assertSame(204, $response['status'], (string) $response['error']);
        $arrived = $this->received();
        self::assertSame(['/poster.jpg'], array_column($arrived, 'path'));
        self::assertArrayNotHasKey('x-api-key', $arrived[0]['headers']);
    }

    public function testAWriteRedirectedToAnotherServerNeverArrives(): void
    {
        [$redirectPort, $receiverPort] = $this->start();

        $response = $this->client()->request(
            'POST',
            'http://127.0.0.1:' . $redirectPort . '/r?to=' . rawurlencode('http://localhost:' . $receiverPort . '/hook'),
            ['X-Api-Key: sentinel-key'],
            ['a' => 1],
            ['follow_location' => true, 'connect_timeout' => 5, 'timeout' => 10, 'log_failure' => false],
        );

        self::assertFalse($response['ok']);
        self::assertSame([], $this->received());
    }

    /**
     * A write answered with a redirect it does not follow was not done, so it is no success. A
     * Sonarr whose URL base the connection leaves out answers a DELETE so, and the app took it as
     * a series removed. A GET keeps the 3xx as an answer, as before.
     */
    public function testAWriteAnsweredWithARedirectItDoesNotFollowFails(): void
    {
        [$redirectPort, $receiverPort] = $this->start();
        $to = 'http://127.0.0.1:' . $redirectPort . '/r?to=' . rawurlencode('http://localhost:' . $receiverPort . '/series/1');

        $deleted = $this->client()->request('DELETE', $to, ['X-Api-Key: sentinel-key'], null, ['connect_timeout' => 5, 'timeout' => 10, 'log_failure' => false]);
        $put = $this->client()->put($to, ['X-Api-Key: sentinel-key'], ['id' => 1]);
        $read = $this->client()->get($to, ['X-Api-Key: sentinel-key'], ['connect_timeout' => 5, 'timeout' => 10]);

        self::assertSame([false, false], [$deleted['ok'], $put['ok']]);
        self::assertGreaterThanOrEqual(300, $deleted['status']);
        self::assertTrue($read['ok']);
        self::assertSame([], $this->received());
    }

    /** Discovery asks this computer's usual ports, and a program on one cannot send it anywhere else. */
    public function testDiscoverysProbeNeverFollowsARedirectToAnotherServer(): void
    {
        [$redirectPort, $receiverPort] = $this->start();
        $logger = self::createStub(LoggerInterface::class);
        $detector = self::createStub(ConnectionDetector::class);
        $detector->method('types')->willReturn(['sonarr']);
        $detector->method('probes')->willReturn([new DetectionProbe(
            'http://127.0.0.1:' . $redirectPort . '/r?to=' . rawurlencode('http://localhost:' . $receiverPort . '/login'),
            '127.0.0.1',
            $redirectPort,
            false,
            ['sonarr'],
        )]);
        $detector->method('identify')->willReturn(null);

        $found = (new ConnectionDetection(new ConnectionDetectorRegistry(['sonarr' => $detector]), new ConnectionHttp($this->client(), $logger), $logger))->detect('');

        self::assertSame([true, []], [$found->isSuccess(), $this->received()]);
    }

    /** @return array{int, int} the redirect server's port and the receiver's */
    private function start(): array
    {
        $this->directory = $this->createTemporaryDirectory('redirect-headers');
        $script = dirname(__DIR__, 3) . '/Support/Http/webhook_receiver_server.php';
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $receiver = proc_open(
            [PHP_BINARY, $script, $this->directory . '/port', $this->directory . '/requests.ndjson', '0', '204', '30'],
            [0 => ['file', $null, 'r'], 1 => ['file', $this->directory . '/out.log', 'w'], 2 => ['file', $this->directory . '/err.log', 'w']],
            $pipes,
        );
        self::assertIsResource($receiver);
        $this->receiver = $receiver;
        $receiverPort = 0;
        $until = microtime(true) + 15;
        while ($receiverPort === 0 && microtime(true) < $until) {
            $receiverPort = (int) @file_get_contents($this->directory . '/port');
            usleep(20_000);
        }
        self::assertGreaterThan(0, $receiverPort, 'The receiver never reported its port.');

        [$this->redirector, $redirectPort] = $this->startBuiltInServer($this->directory, dirname(__DIR__, 3) . '/Support/Http/redirect_router.php');
        fclose($this->connect($redirectPort));

        return [$redirectPort, $receiverPort];
    }

    /** @return list<array{path: string, headers: array<string, string>}> */
    private function received(): array
    {
        $received = [];
        foreach (array_filter(explode("\n", (string) file_get_contents($this->directory . '/requests.ndjson'))) as $line) {
            /** @var array{path: string, headers: array<string, string>} $request */
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $received[] = $request;
        }

        return $received;
    }

    private function client(): HttpClient
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);

        return new HttpClient(self::createStub(LoggerInterface::class), new TlsVerificationPolicy($config), self::destinationPolicy());
    }
}
