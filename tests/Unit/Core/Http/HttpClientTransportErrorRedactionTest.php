<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use PHPUnit\Framework\TestCase;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\FakeCurlHttpClient;
use Tests\Support\Http\ScriptedTlsPolicy;
use Tests\Support\Logging\SpyLogger;

/**
 * Pins that cURL's error text leaves HttpClient with the request's own credentials removed.
 *
 * Every client passes the `error` field on to a log line or a Result message, so this is
 * the one place that covers them all.
 */
final class HttpClientTransportErrorRedactionTest extends TestCase
{
    use BuildsDestinationPolicy;

    private const string SECRET = 'transport-redaction-secret-0123456789';

    public function testAQueryKeyEchoedInTheErrorIsRedactedFromTheResponseAndTheLog(): void
    {
        $logger = new SpyLogger();
        $client = $this->failingClient($logger, 'Could not reach http://media.test/api?apikey=' . self::SECRET);

        $response = $client->get('http://media.test/api?apikey=' . self::SECRET);

        self::assertStringNotContainsString(self::SECRET, (string) $response['error']);
        self::assertStringNotContainsString(self::SECRET, json_encode($logger->entries, JSON_THROW_ON_ERROR));
    }

    public function testAHeaderKeyEchoedInTheErrorIsRedactedFromTheResponse(): void
    {
        $client = $this->failingClient(new SpyLogger(), 'Server said: bad key ' . self::SECRET);

        $response = $client->get('http://media.test/api', ['X-Api-Key: ' . self::SECRET]);

        self::assertStringNotContainsString(self::SECRET, (string) $response['error']);
    }

    public function testAStreamedTransferRedactsItsErrorToo(): void
    {
        $client = $this->failingClient(new SpyLogger(), 'Failed on http://user:' . self::SECRET . '@media.test/file');
        $sink = fopen('php://memory', 'w+b');
        self::assertIsResource($sink);

        $response = $client->getToStream('http://user:' . self::SECRET . '@media.test/file', $sink);

        self::assertStringNotContainsString(self::SECRET, (string) $response['error']);
    }

    public function testErrorTextWithoutACredentialIsUnchanged(): void
    {
        $client = $this->failingClient(new SpyLogger(), 'Failed to connect to media.test port 8989: Connection refused');

        $response = $client->get('http://media.test:8989/api', ['X-Api-Key: ' . self::SECRET]);

        self::assertSame('Failed to connect to media.test port 8989: Connection refused', $response['error']);
    }

    private function failingClient(SpyLogger $logger, string $error): FakeCurlHttpClient
    {
        $client = new FakeCurlHttpClient($logger, new ScriptedTlsPolicy(true), self::destinationPolicy());
        $client->body = false;
        $client->error = $error;

        return $client;
    }
}
