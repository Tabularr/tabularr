<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Net;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Connections\Servarr\ServarrClientProbe;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Http\FakeCurlHttpClient;
use Tests\Support\Http\ScriptedTlsPolicy;
use Tests\Support\Logging\SpyLogger;

/** Verifies redaction across shared transport paths and message truncation. */
final class ConnectionDiagnosticRedactionTest extends TestCase
{
    use BuildsDestinationPolicy;

    private const string SECRET = 'wo45-fabricated-key';
    private const string URL = 'https://operator:private-password@fixture.invalid/api/v3/tag';

    /** @return iterable<string, array{string}> */
    public static function readPaths(): iterable
    {
        yield 'single' => ['single'];
        yield 'batch' => ['batch'];
        yield 'stream' => ['stream'];
    }

    #[DataProvider('readPaths')]
    public function testSharedServarrReadPathsRedactCredentials(string $path): void
    {
        $http = self::createStub(HttpClient::class);
        $response = Fixture::response('', 0, 'Refused ' . self::SECRET . ' and private-password');
        $http->method('get')->willReturn($response);
        $http->method('getConcurrent')->willReturn([4 => $response]);
        $http->method('getToStream')->willReturn($response);
        $logger = new SpyLogger();
        $failures = new ServarrFetchFailureTracker();
        $client = new ServarrClientProbe($logger, $http, $failures);
        $result = match ($path) {
            'batch' => $client->fetchBatch($this->context(), [4 => self::URL])[4],
            'stream' => $client->fetchStream($this->context(), self::URL),
            default => $client->fetch($this->context(), self::URL),
        };

        self::assertNull($result);
        self::assertSame(1, $failures->count());
        self::assertCount(1, $logger->entries);
        self::assertIsString($logger->entries[0]['message']);
        self::assertStringContainsString('Refused [redacted] and [redacted]', $logger->entries[0]['message']);
    }

    /** @return iterable<string, array{string}> */
    public static function errorBodies(): iterable
    {
        yield 'JSON' => ['{"message":"Rejected ' . self::SECRET . '"}'];
        yield 'plain text' => ['Rejected ' . self::SECRET];
        yield 'HTML' => ['<html>Rejected ' . self::SECRET . '</html>'];
        yield 'at truncation limit' => [str_repeat('x', 290) . self::SECRET];
    }

    #[DataProvider('errorBodies')]
    public function testServarrErrorBodiesAreRedactedBeforeTruncation(string $body): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($body, 403)]);
        $result = (new ServarrTagClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker()))->createTag($this->context(), 'example');

        self::assertTrue($result->isCommandFailure());
        self::assertStringContainsString('[redacted]', $result->getMessage());
        self::assertStringNotContainsString('wo45-fabric', $result->getMessage());
        self::assertSame(['X-Api-Key: ' . self::SECRET], $fixture->requests[0][2]);
    }

    public function testJsonErrorMessageRedactsAnEscapedLiteralKey(): void
    {
        $secret = 'key"with/slash';
        $body = json_encode(['message' => 'Rejected ' . $secret], JSON_THROW_ON_ERROR);
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($body, 403)]);
        $result = (new ServarrTagClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker()))->createTag($this->context($secret), 'example');

        self::assertTrue($result->isCommandFailure());
        self::assertStringEndsWith('HTTP 403 Rejected [redacted]', $result->getMessage());
    }

    public function testPlexExceptionRedactsTheLiteralToken(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), new RuntimeException('Refused ' . self::SECRET));
        $result = (new PlexApiClient($fixture->logger, $fixture->http))->getIdentity(self::URL, self::SECRET);

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame('Request failed: Refused [redacted]', $result->getMessage());
        self::assertSame(['Request failed for https://operator:[redacted]@fixture.invalid/api/v3/tag/identity: Refused [redacted]'], $fixture->diagnostics());
    }

    #[DataProvider('readPaths')]
    public function testSuccessfulServarrPayloadsKeepCredentialShapedValues(string $path): void
    {
        $http = self::createStub(HttpClient::class);
        $body = '[{"label":"' . self::SECRET . '"}]';
        $response = Fixture::response($body);
        $http->method('get')->willReturn($response);
        $http->method('getConcurrent')->willReturn([4 => $response]);
        $http->method('getToStream')->willReturnCallback(static function (string $url, mixed $sink) use ($response, $body): array {
            self::assertIsResource($sink);
            fwrite($sink, $body);
            return $response;
        });
        $client = new ServarrClientProbe(new SpyLogger(), $http, new ServarrFetchFailureTracker());
        if ($path === 'stream') {
            $stream = $client->fetchStream($this->context(), self::URL);
            self::assertIsResource($stream);
            self::assertSame($body, stream_get_contents($stream));
            fclose($stream);
            return;
        }
        $result = $path === 'batch'
            ? $client->fetchBatch($this->context(), [4 => self::URL])[4]
            : $client->fetch($this->context(), self::URL);

        self::assertSame([['label' => self::SECRET]], $result);
    }

    /** @return iterable<string, array{bool}> */
    public static function transportPaths(): iterable
    {
        yield 'request' => [false];
        yield 'stream' => [true];
    }

    #[DataProvider('transportPaths')]
    public function testHttpTransportLogsRedactCredentialsWithoutChangingTheRequest(bool $streamed): void
    {
        $logger = new SpyLogger();
        $http = new FakeCurlHttpClient($logger, new ScriptedTlsPolicy(true), self::destinationPolicy());
        $http->body = false;
        $http->error = 'Refused ' . self::SECRET . ' and private-password';
        $headers = ['X-Api-Key: ' . self::SECRET];
        if ($streamed) {
            $sink = fopen('php://temp', 'w+b');
            self::assertIsResource($sink);
            $result = $http->getToStream(self::URL, $sink, $headers);
            fclose($sink);
        } else {
            $result = $http->get(self::URL, $headers);
        }

        self::assertFalse($result['ok']);
        self::assertSame(1, $http->executeCount);
        self::assertSame($headers, $http->option(CURLOPT_HTTPHEADER));
        $messages = $logger->messagesAt(LogLevel::Notice);
        self::assertCount(1, $messages);
        self::assertStringContainsString('Refused [redacted] and [redacted]', $messages[0]);
    }

    /** Builds the authenticated context for a scripted Servarr request. */
    private function context(#[\SensitiveParameter] string $apiKey = self::SECRET): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        return new ServarrContext($meta, '', 'https://fixture.invalid', $apiKey, connectionName: 'Fixture');
    }
}
