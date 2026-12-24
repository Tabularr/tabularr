<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Http;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Proves {@see HttpClient::getConcurrent()} actually overlaps its transfers, and that it
 * stops at the window, and that {@see HttpClient::getEach()} has every request in flight
 * at once, or as many as the window it is given.
 *
 * The whole case for concurrent requests is a claim about time: a satellite walk is thousands of
 * small round trips whose cost is waiting, so overlapping them is most of the win. A unit test
 * cannot check that. A mocked transport returns whatever it is told, in whatever order, and would
 * pass just as happily against a `foreach` of sequential GETs. So this runs against a real listener
 * that holds every request open for a moment and counts how many it is holding at once.
 *
 * The measurement is the server's, not the clock's. Asserting a wall-clock ceiling
 * would make the test a load probe. Green on an idle box, red on a busy one, and
 * proving only that the machine was fast. The high-water mark of simultaneously open
 * connections is the quantity under test, and it is exact.
 *
 * Both directions matter. Too few in flight and the feature does nothing. Too many and a
 * scan opens hundreds of sockets against a *arr that is frequently sharing a NAS with the
 * media. The cap is a promise to someone else's server, and a rolling window that tops
 * itself up wrongly would break it while every response still looks fine.
 */
final class HttpClientConcurrencyWindowTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use BuildsDestinationPolicy;

    use CreatesTemporaryDirectories;

    /** Comfortably more than the window, so the rolling top-up has to run several times. */
    private const int REQUEST_COUNT = 18;

    private const int RESPONSE_DELAY_MS = 250;

    /** How long the server listens before it gives up on requests that never came. */
    private const int SERVER_LIFETIME_SECONDS = 60;

    private string $directory = '';

    /** @var resource|null */
    private $process = null;

    protected function setUp(): void
    {
        parent::setUp();

        $directory = $this->createTemporaryDirectory('http-window') . '/http-window';
        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            self::fail('Could not create the test directory: ' . $directory);
        }
        $this->directory = $directory;
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }

        parent::tearDown();
    }

    public function testTransfersOverlapAndStopAtTheWindow(): void
    {
        $port = $this->startServer();

        /** @var array<int, string> $urls sparse keys on purpose. The caller's own IDs */
        $urls = [];
        for ($index = 0; $index < self::REQUEST_COUNT; $index++) {
            $albumId = 100 + ($index * 7);
            $urls[$albumId] = 'http://127.0.0.1:' . $port . '/api/v1/track?albumId=' . $albumId;
        }

        $responses = $this->client()->getConcurrent($urls, [], ['connect_timeout' => 5, 'timeout' => 30]);

        self::assertSame(array_keys($urls), array_keys($responses), 'One answer per URL, under the caller\'s key.');
        foreach ($responses as $albumId => $response) {
            self::assertTrue($response['ok'], 'Album ' . $albumId . ' did not come back OK: ' . (string) $response['error']);
            // The server echoes the target it was asked for, so this is the real check:
            // not "18 responses arrived" but "response 149 is the answer to album 149".
            self::assertStringContainsString(
                'albumId=' . $albumId,
                $response['body'],
                'Response for album ' . $albumId . ' carries another album\'s body.',
            );
        }

        $this->awaitServerExit();
        $stats = $this->readStats();

        self::assertGreaterThan(
            1,
            $stats['max_concurrent'],
            'Never more than one request in flight — the transfers were serialized, so C5 buys nothing.',
        );
        self::assertLessThanOrEqual(
            SettingsRegistry::SATELLITE_HTTP_CONCURRENCY,
            $stats['max_concurrent'],
            'The rolling window let more transfers in flight than the cap allows.',
        );
        self::assertSame(self::REQUEST_COUNT, $stats['served'], 'The server did not see every request.');
    }

    /**
     * {@see HttpClient::getEach()} has no window. Every request is in flight at once, so a
     * check across several media servers waits for the slowest one, and each request
     * reaches the server with its own headers.
     */
    public function testGetEachSendsEveryRequestAtOnceWithItsOwnHeaders(): void
    {
        $count = SettingsRegistry::SATELLITE_HTTP_CONCURRENCY + 2;
        $port = $this->startServer($count, together: $count);

        $requests = [];
        for ($index = 0; $index < $count; $index++) {
            $requests[] = ['url' => 'http://127.0.0.1:' . $port . '/server/' . $index, 'headers' => ['X-Echo: key-' . $index]];
        }

        $responses = $this->client()->getEach($requests, ['connect_timeout' => 5, 'timeout' => 30]);

        self::assertSame(array_keys($requests), array_keys($responses));
        foreach ($responses as $index => $response) {
            self::assertTrue($response['ok'], 'Request ' . $index . ' did not come back OK: ' . (string) $response['error']);
            self::assertSame([['target' => '/server/' . $index, 'echo' => 'key-' . $index]], json_decode($response['body'], true));
        }

        $this->awaitServerExit();
        $stats = $this->readStats();
        self::assertSame(['max_concurrent' => $count, 'served' => $count], $stats);
    }

    /**
     * With a window, {@see HttpClient::getEach()} keeps that many requests in flight and no more,
     * which is how a read of every account of a server, or every season of a series, asks a few
     * at a time rather than one after another or all at once. Each answer writes its time to the
     * debug log, as a request sent alone does.
     */
    public function testGetEachWithAWindowKeepsThatManyInFlight(): void
    {
        $count = 8;
        $window = 3;
        $port = $this->startServer($count);

        $requests = [];
        for ($index = 0; $index < $count; $index++) {
            $requests[] = ['url' => 'http://127.0.0.1:' . $port . '/account/' . $index, 'headers' => ['X-Echo: token-' . $index]];
        }

        $logger = new SpyLogger();
        $responses = $this->client($logger)->getEach($requests, ['connect_timeout' => 5, 'timeout' => 30], $window);

        self::assertSame(array_keys($requests), array_keys($responses));
        foreach ($responses as $index => $response) {
            self::assertTrue($response['ok'], 'Request ' . $index . ' did not come back OK: ' . (string) $response['error']);
            self::assertSame([['target' => '/account/' . $index, 'echo' => 'token-' . $index]], json_decode($response['body'], true));
        }

        $this->awaitServerExit();
        $stats = $this->readStats();
        self::assertSame($count, $stats['served']);
        self::assertGreaterThan(1, $stats['max_concurrent'], 'The requests were sent one after another.');
        self::assertLessThanOrEqual($window, $stats['max_concurrent'], 'More requests were in flight than the window allows.');
        $timed = array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Debug && is_string($entry['message']) && preg_match('~^response: 200 in [0-9,]+ ms GET http://127\.0\.0\.1:[0-9]+/account/[0-9]$~', $entry['message']) === 1);
        self::assertCount($count, $timed);
    }

    /** Starts the helper listener, which answers once `$together` requests are open at once, and returns the port it chose. */
    private function startServer(int $expected = self::REQUEST_COUNT, int $together = 0): int
    {
        $script = dirname(__DIR__, 3) . '/Support/Http/concurrent_echo_server.php';
        self::assertFileExists($script);

        $descriptors = [
            0 => ['file', $this->nullDevice(), 'r'],
            1 => ['file', $this->directory . '/server-out.log', 'w'],
            2 => ['file', $this->directory . '/server-err.log', 'w'],
        ];

        // PHP_BINARY is the interpreter running PHPUnit, which is a real CLI php by
        // definition. The FrankenPHP caveat that PhpCliCommand exists for cannot apply
        // to a test process.
        $process = proc_open(
            [PHP_BINARY, $script, $this->portFile(), $this->statsFile(), (string) self::RESPONSE_DELAY_MS, (string) $expected, (string) self::SERVER_LIFETIME_SECONDS, (string) $together],
            $descriptors,
            $pipes,
        );
        self::assertIsResource($process, 'Could not start the concurrency test server.');
        $this->process = $process;

        $waitUntil = microtime(true) + 15.0;
        while (microtime(true) < $waitUntil) {
            if (is_file($this->portFile())) {
                $port = (int) trim((string) file_get_contents($this->portFile()));
                if ($port > 0) {
                    return $port;
                }
            }
            usleep(20_000);
        }

        self::fail('The test server never reported a port. stderr: ' . (string) @file_get_contents($this->directory . '/server-err.log'));
    }

    /**
     * Waits for the server to exit, which it does once it has served every request.
     *
     * The server rewrites its stats after the socket it answers on is closed, so the client
     * can hold its last response while the file is still being truncated and rewritten.
     * After the exit the file is final.
     */
    private function awaitServerExit(): void
    {
        $process = $this->process;
        self::assertIsResource($process);

        $waitUntil = microtime(true) + self::SERVER_LIFETIME_SECONDS + 15.0;
        while (proc_get_status($process)['running']) {
            if (microtime(true) >= $waitUntil) {
                self::fail('The test server was still running after it should have served every request.');
            }
            usleep(20_000);
        }
    }

    /** @return array{max_concurrent: int, served: int} */
    private function readStats(): array
    {
        $raw = (string) @file_get_contents($this->statsFile());
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded, 'The test server wrote no usable stats: ' . $raw);

        $maxConcurrent = $decoded['max_concurrent'] ?? 0;
        $served = $decoded['served'] ?? 0;
        self::assertIsInt($maxConcurrent);
        self::assertIsInt($served);

        return ['max_concurrent' => $maxConcurrent, 'served' => $served];
    }

    private function portFile(): string
    {
        return $this->directory . '/port';
    }

    private function statsFile(): string
    {
        return $this->directory . '/stats.json';
    }

    private function nullDevice(): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    }

    private function client(?LoggerInterface $logger = null): HttpClient
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);

        return new HttpClient($logger ?? self::createStub(LoggerInterface::class), new TlsVerificationPolicy($config), self::destinationPolicy());
    }
}
