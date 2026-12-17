<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Jellyfin\Clients;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionNameAt;
use App\Connections\Registry\ConnectionRegistry;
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
        $get = ' GET https://user:[redacted]@host.test/Library/VirtualFolders: ';
        $unreadable = 'The media server at host.test sent an answer Tabularr could not read.';
        foreach ([199, 300, 401, 403, 404, 429, 500, 503] as $status) {
            $why = $status === 401 || $status === 403
                ? 'The media server at host.test refused the API key.'
                : 'The media server at host.test answered with an error of its own.';
            yield 'HTTP ' . $status => [$status, '{}', null, ResultSubtype::RuntimeFailure, $why . $get . 'HTTP ' . $status . ' {}'];
        }
        yield 'empty' => [200, '', null, ResultSubtype::RuntimeFailure, $unreadable . $get . 'HTTP 200'];
        yield 'timeout' => [0, '', 'Operation timed out', ResultSubtype::RuntimeFailure, 'The media server did not answer at host.test.' . $get . 'Operation timed out'];
        yield 'malformed' => [200, '{', null, ResultSubtype::InvalidJsonFailure, $unreadable . $get . JsonErrorText::of('{')];
        foreach (['null', 'false', '12', '"text"'] as $body) {
            yield 'scalar ' . $body => [200, $body, null, ResultSubtype::RuntimeFailure, $unreadable . $get . 'the answer was not a JSON array'];
        }
    }

    /** Read failures preserve their subtype, say why in the one line a failed request gets, and redact credentials in the request URL. */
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

    /** @return iterable<string, array{int, ?string, ResultSubtype}> */
    public static function pageAnswers(): iterable
    {
        foreach ([400, 401, 404, 410] as $status) {
            yield 'HTTP ' . $status => [$status, null, ResultSubtype::InvalidArgumentFailure];
        }
        foreach ([408, 425, 429, 500, 503] as $status) {
            yield 'HTTP ' . $status => [$status, null, ResultSubtype::RuntimeFailure];
        }
        yield 'timeout' => [0, 'Operation timed out', ResultSubtype::RuntimeFailure];
    }

    /**
     * A page of a listing the server refused as a request is an invalid argument failure, which
     * the walk does not ask for again, on Jellyfin and on Plex, and every answer a second request
     * can get past stays a runtime failure, which the walk asks for once more. Other requests keep
     * the runtime failure for every status, as {@see testReadFailuresKeepTypedReasonsAndRedactTheUrl()} pins.
     */
    #[DataProvider('pageAnswers')]
    public function testAListingPageTheServerRefusedIsAnInvalidArgumentFailure(int $status, ?string $error, ResultSubtype $subtype): void
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => false, 'status' => $status, 'body' => $status > 0 ? 'Error processing request.' : '', 'error' => $error, 'content_type' => 'text/plain']);
        $jellyfin = new JellyfinFamilyApiClient(new SpyLogger(), $http);
        $plex = new PlexApiClient(new SpyLogger(), $http);

        self::assertSame([$subtype, $subtype, $subtype], [
            $jellyfin->getItems('http://host.test', 'key', 'series-gone', ['Episode'], 0, 500)->getSubtype(),
            $jellyfin->getSeriesCounts('http://host.test', 'key', 'library', 'admin', 0, 500, JellyfinFamilyApiClient::WALK_ORDER)->getSubtype(),
            $plex->getSectionItems('http://host.test', 'token', '1', 1, 0, 500)->getSubtype(),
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

    /**
     * A request to a connection's address names the connection, as the person named it, rather
     * than "The media server" or the type, so the Events row and the message of the task that read
     * it say which server did not answer.
     */
    public function testAFailedRequestToAConnectionsAddressNamesTheConnection(): void
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([
            new Connection('lab_jellyfin', 'Lab Jellyfin', 'jellyfin', true, '192.168.1.200', 8096, false, '', 'k', ''),
            new Connection('lab_plex', 'Lab Plex', 'plex', true, '192.168.1.200', 32400, false, '', 'k', ''),
        ]);
        $names = new ConnectionNameAt($registry);
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturn(['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Failed to connect', 'errno' => CURLE_COULDNT_CONNECT, 'content_type' => '']);

        $jellyfin = (new JellyfinFamilyApiClient(new SpyLogger(), $http, $names))->getLibraries('http://192.168.1.200:8096', 'jellyfin-secret');
        $plex = (new PlexApiClient(new SpyLogger(), $http, $names))->getSections('http://192.168.1.200:32400', 'plex-secret');

        self::assertTrue($jellyfin->isFailure());
        self::assertTrue($plex->isFailure());
        self::assertStringStartsWith('Lab Jellyfin did not answer at 192.168.1.200:8096; nothing is accepting connections there.', $jellyfin->getMessage());
        self::assertStringStartsWith('Lab Plex did not answer at 192.168.1.200:32400; nothing is accepting connections there.', $plex->getMessage());
    }
}
