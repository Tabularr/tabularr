<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Http;

use App\Config\Config;
use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * {@see HttpClient::postEach()} sends every request at once, each with its own headers and
 * the exact bytes it was given, and answers under the caller's keys.
 */
final class HttpClientPostEachTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use BuildsDestinationPolicy;

    use CreatesTemporaryDirectories;

    private const int DELAY_MS = 300;

    /** @var resource|null */
    private $process = null;

    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = $this->createTemporaryDirectory('post-each');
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

    public function testEveryRequestIsInFlightAtOnceWithItsOwnBody(): void
    {
        $port = $this->startReceiver();
        $requests = [];
        foreach ([31, 7, 19, 2] as $key) {
            $requests[$key] = [
                'url'     => 'http://127.0.0.1:' . $port . '/hook/' . $key,
                'headers' => ['X-Key: key-' . $key],
                'body'    => '{"key": ' . $key . ',  "spacing": "kept"}',
            ];
        }

        $responses = $this->client()->postEach($requests, ['connect_timeout' => 5, 'timeout' => 30]);

        self::assertSame([31, 7, 19, 2], array_keys($responses));
        foreach ($responses as $key => $response) {
            self::assertSame(204, $response['status'], 'Request ' . $key . ': ' . (string) $response['error']);
            self::assertGreaterThanOrEqual(self::DELAY_MS - 50, $response['duration_ms'] ?? 0);
        }
        $received = $this->received();
        self::assertCount(4, $received);
        foreach ($requests as $key => $request) {
            $seen = $received['/hook/' . $key];
            self::assertSame('POST', $seen['method']);
            self::assertSame($request['body'], $seen['body']);
            self::assertSame('key-' . $key, $seen['headers']['x-key']);
            self::assertSame('application/json', $seen['headers']['content-type']);
        }
        $open = array_column($received, 'open');
        sort($open);
        self::assertSame([1, 2, 3, 4], $open, 'The requests were not all in flight at once.');
    }

    public function testAnUnansweredRequestIsAFailureUnderItsKey(): void
    {
        $responses = $this->client()->postEach([5 => ['url' => 'http://127.0.0.1:1/hook', 'headers' => [], 'body' => '{}']], ['connect_timeout' => 1, 'timeout' => 2, 'log_failure' => false]);

        self::assertSame([5], array_keys($responses));
        self::assertFalse($responses[5]['ok']);
        self::assertNotNull($responses[5]['error']);
    }

    /** @return array<string, array{method: string, path: string, headers: array<string, string>, body: string, open: int}> by path */
    private function received(): array
    {
        $received = [];
        foreach (array_filter(explode("\n", (string) file_get_contents($this->directory . '/requests.ndjson'))) as $line) {
            /** @var array{method: string, path: string, headers: array<string, string>, body: string, open: int} $request */
            $request = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $received[$request['path']] = $request;
        }

        return $received;
    }

    private function startReceiver(): int
    {
        $script = dirname(__DIR__, 3) . '/Support/Http/webhook_receiver_server.php';
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [PHP_BINARY, $script, $this->directory . '/port', $this->directory . '/requests.ndjson', (string) self::DELAY_MS, '204', '30'],
            [0 => ['file', $null, 'r'], 1 => ['file', $this->directory . '/out.log', 'w'], 2 => ['file', $this->directory . '/err.log', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->process = $process;
        $until = microtime(true) + 15;
        while (microtime(true) < $until) {
            $port = (int) @file_get_contents($this->directory . '/port');
            if ($port > 0) {
                return $port;
            }
            usleep(20_000);
        }
        self::fail('The receiver never reported its port.');
    }

    private function client(): HttpClient
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);

        return new HttpClient(self::createStub(LoggerInterface::class), new TlsVerificationPolicy($config), self::destinationPolicy());
    }
}
