<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use App\Config\Config;
use App\Core\Http\HttpClient;
use App\Core\Http\TlsVerificationPolicy;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;

/**
 * {@see HttpClient::getConcurrent()}. The reporting half.
 *
 * Its callers map responses onto records by key: album 41's tracks, series 92's episodes.
 * So the contract that matters is not "it is fast" but one answer per input, under the
 * caller's own key. A gap does not read as "this one failed". It reads as "you did not
 * ask", and the caller carries on with that album's tracks quietly missing.
 *
 * That the transfers actually overlap, and that the window caps how many are in flight,
 * is measured against a real server in
 * {@see \Tests\Integration\Core\Http\HttpClientConcurrencyWindowTest}. A claim about
 * timing cannot be made with mocks.
 */
final class HttpClientGetConcurrentTest extends TestCase
{
    use BuildsDestinationPolicy;

    /** Nothing listens here, so every transfer fails at connect. Immediately, on loopback. */
    private const string DEAD_HOST = 'http://127.0.0.1:1';

    private function client(): HttpClient
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityCertificateValidation')->willReturn(TlsVerificationPolicy::ENABLED);

        return new HttpClient(self::createStub(LoggerInterface::class), new TlsVerificationPolicy($config), self::destinationPolicy());
    }

    public function testEveryUrlComesBackUnderItsOwnKey(): void
    {
        $urls = [
            41 => self::DEAD_HOST . '/api/v1/track?albumId=41',
            42 => self::DEAD_HOST . '/api/v1/track?albumId=42',
            99 => self::DEAD_HOST . '/api/v1/track?albumId=99',
        ];

        $responses = $this->client()->getConcurrent($urls, [], ['connect_timeout' => 1, 'timeout' => 2]);

        //  The caller's keys, in the caller's order. Sparse album IDs are the normal
        // case, and array_values() anywhere in the implementation would silently
        // re-attribute every response to the wrong album.
        self::assertSame([41, 42, 99], array_keys($responses));

        foreach ($responses as $response) {
            // A transfer that never happened must be visible as a failure: curl_multi only
            // copies a transfer's result onto its handle when the message queue is
            // drained, and without that a refused connection reads as a blank 200. Which
            // a caller would cache as "this album has no tracks".
            self::assertFalse($response['ok']);
            self::assertNotNull($response['error']);
            self::assertNotSame('', $response['error']);
            self::assertSame('', $response['body']);
        }
    }

    public function testMoreUrlsThanTheWindowStillAllComeBack(): void
    {
        // The rolling window tops itself up as transfers finish; a bug in that loop shows
        // up as the tail of the list never being started at all.
        $urls = [];
        for ($index = 0; $index < 20; $index++) {
            $urls[$index] = self::DEAD_HOST . '/api/v1/track?albumId=' . $index;
        }

        $responses = $this->client()->getConcurrent($urls, [], ['connect_timeout' => 1, 'timeout' => 2]);

        self::assertCount(20, $responses);
        self::assertSame(array_keys($urls), array_keys($responses));
        foreach ($responses as $response) {
            self::assertFalse($response['ok']);
            self::assertNotNull($response['error']);
        }
    }

    public function testAskingForNothingMakesNoRequests(): void
    {
        self::assertSame([], $this->client()->getConcurrent([]));
    }

    public function testKeysAreNotRenumberedByTheOrderResponsesArriveIn(): void
    {
        // Descending keys: an implementation that sorted, or that rebuilt the list as
        // transfers completed, would hand album 10's answer to album 30. Completion order
        // is the remote service's business and is never the caller's order.
        $urls = [
            30 => self::DEAD_HOST . '/api/v1/track?albumId=30',
            20 => self::DEAD_HOST . '/api/v1/track?albumId=20',
            10 => self::DEAD_HOST . '/api/v1/track?albumId=10',
        ];

        self::assertSame(
            [30, 20, 10],
            array_keys($this->client()->getConcurrent($urls, [], ['connect_timeout' => 1, 'timeout' => 2])),
        );
    }
}
