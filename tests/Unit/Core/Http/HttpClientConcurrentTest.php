<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Config\Config;
use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;

/**
 * {@see HttpClient::postConcurrent()}. The multi-handle path, which the rest of the
 * suite only ever sees mocked.
 *
 * What is pinned here is the reporting, not the concurrency: a caller
 * ({@see \App\Scheduling\IdleMemoryReleaser}) matches responses to the probes it asked
 * for by position and decides whether to keep probing from what came back, so a
 * transfer that never happened must arrive as a failure. Not as a gap in the list, and
 * not as a blank success. The concurrency itself needs a live worker pool to observe and
 * is proven against one; see the class docblock.
 */
final class HttpClientConcurrentTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use BuildsDestinationPolicy;

    /** Nothing listens here, so every transfer fails at connect. Immediately, on loopback. */
    private const string DEAD_URL = 'http://127.0.0.1:1/ui/system/memory/idle-release';

    private function client(): HttpClient
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);

        return new HttpClient(self::createStub(LoggerInterface::class), new TlsVerificationPolicy($config), self::destinationPolicy());
    }

    public function testEveryCopyComesBackEvenWhenTheTransferNeverHappened(): void
    {
        $responses = $this->client()->postConcurrent(
            self::DEAD_URL,
            3,
            ['Authorization: Bearer test'],
            ['only_if_idle_seconds' => 1800],
            ['connect_timeout' => 1, 'timeout' => 2],
        );

        self::assertCount(3, $responses);

        foreach ($responses as $response) {
            //  The failure has to be visible. curl_multi only copies a transfer's result
            // onto its handle when the message queue is drained; without that drain
            // curl_errno() answers 0 and a refused connection reads as an empty, status-0
            // "success", which a caller counting healthy answers would believe.
            self::assertFalse($response['ok']);
            self::assertNotNull($response['error']);
            self::assertNotSame('', $response['error']);
            self::assertSame('', $response['body']);
        }
    }

    public function testAskingForNoCopiesMakesNoRequests(): void
    {
        self::assertSame([], $this->client()->postConcurrent(self::DEAD_URL, 0));
    }

    public function testALoopbackCallIgnoresAProxyTheEnvironmentConfigured(): void
    {
        // libcurl picks `http_proxy` up out of the process environment on its own, so a
        // caller that never asked for a proxy still gets one. And sending a loopback URL
        // to a proxy fails in the shape that is hardest to read: connect succeeds, nothing
        // comes back, the transfer dies on the total timeout with 0 bytes. In the log that
        // is indistinguishable from "our own web tier is wedged".
        // A listening socket that is never accept()ed from: the kernel's backlog completes
        // the handshake, so a transfer that reaches it connects and then waits out the
        // total timeout. That is what makes the two outcomes tell themselves apart without
        // depending on how a given cURL build words a connect failure. Reaching this
        // socket is the only way to get "0 bytes received", and the proxy's port is dead.
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($listener, 'Could not open the local listener: ' . $errstr);
        $port = (int) explode(':', (string) stream_socket_get_name($listener, false))[1];

        $previousProxy = getenv('http_proxy');
        $previousNoProxy = getenv('no_proxy');
        putenv('http_proxy=http://127.0.0.1:1');
        putenv('no_proxy=');

        try {
            $responses = $this->client()->postConcurrent(
                'http://127.0.0.1:' . $port . '/ui/system/memory/idle-release',
                1,
                [],
                ['only_if_idle_seconds' => 1800],
                ['connect_timeout' => 1, 'timeout' => 2],
            );
        } finally {
            $previousProxy === false ? putenv('http_proxy') : putenv('http_proxy=' . $previousProxy);
            $previousNoProxy === false ? putenv('no_proxy') : putenv('no_proxy=' . $previousNoProxy);
            fclose($listener);
        }

        self::assertFalse($responses[0]['ok']);
        self::assertStringContainsString(
            '0 bytes received',
            (string) $responses[0]['error'],
            'The transfer went to the proxy instead of straight to the loopback address.',
        );
    }
}
