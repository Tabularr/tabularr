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
 * Proves `max_bytes` cuts a body off on the ordinary {@see HttpClient::get()} path.
 *
 * It is here rather than beside the other handle tests because the option cannot be
 * proven against a fake. A double records that `CURLOPT_PROGRESSFUNCTION` was installed
 * and replays whatever ticks the test scripts, so it answers "was the cap set up the way
 * this class sets it up" and never "does a real transfer stop". That distinction is the
 * whole reason this file exists: `IconProxyController` passed `max_bytes` to `get()` for
 * months, the cap was read only by `getToStream()`, and the test over it asserted that
 * the option had been passed. It was green the entire time. A 2 MiB body from a real
 * listener is the instrument that would have failed.
 *
 * Both directions are measured. Without the cap the whole body arrives, which is what
 * makes the capped run evidence rather than a transfer that failed for some other reason.
 */
final class HttpClientByteCapTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use BuildsDestinationPolicy;

    use CreatesTemporaryDirectories;

    /** Far past any cap under test, and past cURL's buffers, so the callback fires often. */
    private const int BODY_BYTES = 2 * 1024 * 1024;

    private const int CAP_BYTES = 1024;

    private string $directory = '';

    /** @var resource|null */
    private $process = null;

    protected function setUp(): void
    {
        parent::setUp();

        $directory = $this->createTemporaryDirectory('http-cap') . '/http-cap';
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

    public function testAnUncappedGetReceivesTheWholeBodyAndACappedOneDoesNot(): void
    {
        $url = 'http://127.0.0.1:' . $this->startServer(2) . '/big.bin';
        $client = $this->client();

        $whole = $client->get($url, [], ['timeout' => 30, 'connect_timeout' => 5]);

        self::assertTrue($whole['ok'], 'the control transfer failed: ' . (string) $whole['error']);
        self::assertSame(self::BODY_BYTES, strlen($whole['body']), 'the server did not send the whole body');
        self::assertSame(CURLE_OK, $whole['errno']);

        $capped = $client->get($url, [], [
            'timeout'         => 30,
            'connect_timeout' => 5,
            'max_bytes'       => self::CAP_BYTES,
            'log_failure'     => false,
        ]);

        self::assertSame(
            CURLE_ABORTED_BY_CALLBACK,
            $capped['errno'],
            'the transfer was not stopped by the cap: ' . var_export($capped['error'], true),
        );
        self::assertNotNull($capped['error']);
        self::assertFalse($capped['ok']);
        // cURL discards the buffer of a transfer it abandoned, so a capped GET yields no
        // body at all rather than the first `max_bytes` of one. A caller that wants the
        // prefix streams into a sink of its own.
        self::assertSame('', $capped['body']);
    }

    /** Starts the helper listener and returns the port it chose. */
    private function startServer(int $requests): int
    {
        $script = dirname(__DIR__, 3) . '/Support/Http/large_body_server.php';
        self::assertFileExists($script);

        $descriptors = [
            0 => ['file', $this->nullDevice(), 'r'],
            1 => ['file', $this->directory . '/server-out.log', 'w'],
            2 => ['file', $this->directory . '/server-err.log', 'w'],
        ];

        $process = proc_open(
            [PHP_BINARY, $script, $this->portFile(), (string) self::BODY_BYTES, (string) $requests, '60'],
            $descriptors,
            $pipes,
        );
        self::assertIsResource($process, 'Could not start the byte cap test server.');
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

    private function portFile(): string
    {
        return $this->directory . '/port';
    }

    private function nullDevice(): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    }

    private function client(): HttpClient
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);

        return new HttpClient(self::createStub(LoggerInterface::class), new TlsVerificationPolicy($config), self::destinationPolicy());
    }
}
