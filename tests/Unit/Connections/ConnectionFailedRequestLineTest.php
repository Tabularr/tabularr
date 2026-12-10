<?php

declare(strict_types=1);

namespace Tests\Unit\Connections;

use App\Connections\Jellyfin\Cover\JellyfinFamilyArtworkClient;
use App\Connections\Jellyfin\Cover\JellyfinFamilyCastPhotoSource;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Cover\PlexArtworkClient;
use App\Connections\Plex\Cover\PlexCastPhotoSource;
use App\Connections\Plex\EpisodeOrders\PlexMetadataClient;
use App\Connections\Plex\WatchHistory\PlexAccountClient;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Http\HttpClient;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * One failed request to a media server, to plex.tv, or in a dialog that waits on a connection
 * writes one line a person sees on the Events page, the sentence every connection uses followed by
 * the method, the address, and the transfer library's words, and the HTTP client writes no line of
 * its own beside it. A client that returns a Result returns the sentence a person reads, with the
 * request as its cause, which its caller logs as one line, and a client that returns an image or
 * nothing writes the line itself.
 */
final class ConnectionFailedRequestLineTest extends TestCase
{
    private const string REFUSED = 'Failed to connect port after 2041 ms: Could not connect to server';

    /** @return array<string, array{\Closure(HttpClient, SpyLogger): mixed, string}> */
    public static function reads(): array
    {
        $plex = new Connection('plex_main', 'Plex at <home>', 'plex', true, '127.0.0.1', 32400, false, '', 'token', '');
        $jellyfin = new Connection('jellyfin_main', 'Jellyfin & co', 'jellyfin', true, '127.0.0.1', 8096, false, '', 'token', '');
        $registry = static function (): ConnectionRegistry {
            $registry = self::createStub(ConnectionRegistry::class);
            $registry->method('buildConnectionBaseUrl')->willReturnCallback(static fn(Connection $connection): string => 'http://' . $connection->address . ':' . $connection->port);

            return $registry;
        };

        return [
            'Plex artwork' => [
                static fn(HttpClient $http, SpyLogger $logger): mixed => (new PlexArtworkClient($http, $logger))->fetchArt('http://127.0.0.1:32400', 'token', 7, 'thumb'),
                'Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there. GET http://127.0.0.1:32400/library/metadata/7: ',
            ],
            'Plex cast photo' => [
                static fn(HttpClient $http, SpyLogger $logger): mixed => (new PlexCastPhotoSource($registry(), $http, $logger))->fetchPhoto('/library/metadata/7/thumb/1', [$plex]),
                'Plex at <home> did not answer at 127.0.0.1:32400; nothing is accepting connections there. GET http://127.0.0.1:32400/library/metadata/7/thumb/1: ',
            ],
            'Jellyfin artwork' => [
                static fn(HttpClient $http, SpyLogger $logger): mixed => (new JellyfinFamilyArtworkClient($http, $logger))->fetchArt('http://127.0.0.1:8096', 'token', 'abc', 'Primary'),
                'The media server did not answer at 127.0.0.1:8096; nothing is accepting connections there. GET http://127.0.0.1:8096/Items/abc/Images/Primary: ',
            ],
            'Jellyfin cast photo' => [
                static fn(HttpClient $http, SpyLogger $logger): mixed => (new JellyfinFamilyCastPhotoSource($registry(), $http, $logger))->fetchPhoto((string) JellyfinFamilyCastPhotoSource::photoUrl('jellyfin', 'jellyfin_main', 'abc', 'tag1'), [$jellyfin]),
                'Jellyfin & co did not answer at 127.0.0.1:8096; nothing is accepting connections there. GET http://127.0.0.1:8096/Items/abc/Images/Primary?tag=tag1',
            ],
            'Plex metadata service, one list' => [
                static fn(HttpClient $http, SpyLogger $logger): mixed => (new PlexMetadataClient($http))->children('token', 'client', 'm1', 'tvdbAiring'),
                "Plex's metadata service did not answer at metadata.provider.plex.tv; nothing is accepting connections there. | cause: GET https://metadata.provider.plex.tv/library/metadata/m1/children?",
            ],
            'Plex metadata service, several lists' => [
                static fn(HttpClient $http, SpyLogger $logger): mixed => (new PlexMetadataClient($http))->childrenOfEach('token', 'client', [1 => 'm1'], 'tvdbAiring')[1],
                "Plex's metadata service did not answer at metadata.provider.plex.tv; nothing is accepting connections there. | cause: GET https://metadata.provider.plex.tv/library/metadata/m1/children?",
            ],
            'plex.tv account' => [
                static fn(HttpClient $http, SpyLogger $logger): mixed => (new PlexAccountClient($http))->accountId('token', 'client'),
                'plex.tv did not answer at plex.tv; nothing is accepting connections there. | cause: GET https://plex.tv/api/v2/user: ',
            ],
            "Plex's clock" => [
                static fn(HttpClient $http, SpyLogger $logger): mixed => (new PlexApiClient($logger, $http))->getServerTime('http://127.0.0.1:32400', 'token'),
                'Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there. | cause: GET http://127.0.0.1:32400/identity: ',
            ],
            'a sign-in a dialog waits on' => [
                static fn(HttpClient $http, SpyLogger $logger): mixed => (new ConnectionHttp($http, $logger))->interactiveSend('POST', 'http://127.0.0.1:6767/api/system/status', [], null, 'Bazarr'),
                'Bazarr did not answer at 127.0.0.1:6767; nothing is accepting connections there. | cause: POST http://127.0.0.1:6767/api/system/status: ',
            ],
            "the Test button's request" => [
                static fn(HttpClient $http, SpyLogger $logger): mixed => (new ConnectionHttp($http, $logger))->testGet('http://127.0.0.1:8989/api/v3/system/status', [], ['timeout' => 20]),
                '',
            ],
        ];
    }

    /** @param \Closure(HttpClient, SpyLogger): mixed $read */
    #[DataProvider('reads')]
    public function testAFailedRequestWritesOneLineAndTheHttpClientNone(\Closure $read, string $line): void
    {
        $asked = [];
        $refused = ['ok' => false, 'status' => 0, 'body' => '', 'error' => self::REFUSED, 'errno' => CURLE_COULDNT_CONNECT, 'content_type' => '', 'connected' => false];
        $http = self::createStub(HttpClient::class);
        foreach (['get', 'request'] as $method) {
            $http->method($method)->willReturnCallback(static function (mixed ...$arguments) use (&$asked, $refused): array {
                $options = end($arguments);
                $asked[] = is_array($options) ? $options : [];

                return $refused;
            });
        }
        $http->method('getEach')->willReturnCallback(static function (array $requests, array $options = []) use (&$asked, $refused): array {
            $asked[] = $options;

            return array_map(static fn(): array => $refused, $requests);
        });
        $logger = new SpyLogger();

        $result = $read($http, $logger);
        if ($result instanceof Result) {
            (new ResultHandler($logger))->log($result, __METHOD__);
        }

        $lines = [...$logger->messagesAt(LogLevel::Notice), ...$logger->messagesAt(LogLevel::Warning), ...$logger->messagesAt(LogLevel::Error)];
        if ($line === '') {
            // The Test button's Result is the line, and the request's own answer is a success the tester reads.
            self::assertSame([], $lines);
        } else {
            self::assertCount(1, $lines, implode("\n", $lines));
            self::assertStringStartsWith($line, $lines[0]);
        }
        self::assertNotSame([], $asked);
        self::assertSame(array_fill(0, count($asked), false), array_map(static fn(array $options): mixed => $options['log_failure'] ?? true, $asked), 'The HTTP client writes no line of its own for the request.');
    }
}
