<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Clients;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use App\Core\Models\ResultSubtype;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonErrorText;
use Tests\Support\Logging\SpyLogger;

/** Pins read failures and URL redaction using scripted HTTP responses. */
final class JellyfinFamilyApiClientFailureTest extends TestCase
{
    /** @return iterable<string, array{int, string, ?string, ResultSubtype, string}> */
    public static function responses(): iterable
    {
        $url = 'https://user:[redacted]@host.test/Library/VirtualFolders';
        foreach ([199, 300, 401, 403, 404, 429, 500, 503] as $status) {
            yield 'HTTP ' . $status => [$status, '{}', null, ResultSubtype::RuntimeFailure, 'HTTP ' . $status . ' from ' . $url];
        }
        yield 'empty' => [200, '', null, ResultSubtype::RuntimeFailure, 'Empty response from ' . $url];
        yield 'timeout' => [0, '', 'Operation timed out', ResultSubtype::RuntimeFailure, 'Empty response from ' . $url . ': Operation timed out'];
        yield 'malformed' => [200, '{', null, ResultSubtype::InvalidJsonFailure, 'Invalid JSON from ' . $url . ': ' . JsonErrorText::of('{')];
        foreach (['null', 'false', '12', '"text"'] as $body) {
            yield 'scalar ' . $body => [200, $body, null, ResultSubtype::RuntimeFailure, 'Non-array JSON body from ' . $url];
        }
    }

    /** Read failures preserve their subtype and redact credentials in the request URL. */
    #[DataProvider('responses')]
    public function testReadFailuresKeepTypedReasonsAndRedactTheUrl(int $status, string $body, ?string $error, ResultSubtype $subtype, string $message): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => $status === 200, 'status' => $status, 'body' => $body, 'error' => $error, 'content_type' => 'application/json']);
        $result = (new JellyfinFamilyApiClient(new SpyLogger(), $http))->getLibraries('https://user:password@host.test', 'jellyfin-secret');
        self::assertSame([false, $subtype, 'JellyfinFamilyApiClient', $message], [
            $result->isSuccess(), $result->getSubtype(), $result->getCategory(), $result->getMessage(),
        ]);
    }

    /** Transport exceptions produce a logged runtime failure. */
    public function testTransportExceptionBecomesALoggedRuntimeFailure(): void
    {
        $logger = new SpyLogger();
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willThrowException(new \RuntimeException('Socket timeout.'));
        $result = (new JellyfinFamilyApiClient($logger, $http))->getLibraries('https://user:password@host.test', 'jellyfin-secret');
        self::assertSame([false, ResultSubtype::RuntimeFailure, 'Request failed: Socket timeout.', [
            'Request failed for https://user:[redacted]@host.test/Library/VirtualFolders: Socket timeout.',
        ]], [$result->isSuccess(), $result->getSubtype(), $result->getMessage(), $logger->messagesAt(LogLevel::Error)]);
    }
}
