<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Web\Services\ConnectionRootFolderProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Connections\ConnectionPorts;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;
use Tests\Support\Logging\SpyLogger;

/**
 * Pins root discovery shapes, authentication, and offline failure notes.
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ConnectionRootFolderProbeTest extends TestCase
{
    /** @return iterable<string, array{string, string, list<string>, string}> */
    public static function shapes(): iterable
    {
        foreach (['sonarr', 'radarr', 'lidarr'] as $type) {
            yield $type => [$type, '[{"path":" /media/Movies "},null,4,{"path":""},{"other":1},{"path":"/media/Movies"},{"path":"/media/TV"}]', ['/media/Movies', '/media/TV'], 'Root folders read.'];
        }
        yield 'Plex' => ['plex', '{"MediaContainer":{"Directory":[null,{"Location":[null,{"path":" /media/Movies "},{"path":"/media/Movies"},{"path":""}]},{"Location":false},{"Location":[{"path":"/media/TV"},{}]}]}}', ['/media/Movies', '/media/TV'], 'Section locations read.'];
        foreach (['jellyfin', 'emby'] as $type) {
            yield $type => [$type, '[null,{"Locations":[" /media/Movies ","/media/Movies",""]},{"Locations":false},{"Locations":["/media/TV"]},{}]', ['/media/Movies', '/media/TV'], 'Virtual folders read.'];
        }
        yield 'missing container' => ['plex', '{}', [], 'Section locations read.'];
        yield 'scalar container' => ['plex', '{"MediaContainer":false}', [], 'Section locations read.'];
        yield 'scalar directories' => ['plex', '{"MediaContainer":{"Directory":false}}', [], 'Section locations read.'];
        yield 'empty Servarr' => ['sonarr', '[]', [], 'Root folders read.'];
        yield 'empty virtual folders' => ['jellyfin', '[]', [], 'Virtual folders read.'];
    }

    /** @param list<string> $roots */
    #[DataProvider('shapes')]
    public function testRootsAreCleanedWithoutChangingTheirOrder(string $type, string $body, array $roots, string $message): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response($body)]);
        $probe = $this->probe($fixture);
        $result = $probe->rootsFor(self::connection(' ' . strtoupper($type) . ' ', ' ' . Fixture::SECRET . ' '));

        self::assertSame(
            [[true, null, $message, 'ConnectionRootFolderProbe', 'debug', $roots],
                [self::request($type, Fixture::SECRET)], []],
            [Fixture::result($result), $fixture->requests, $fixture->diagnostics()],
        );
    }

    /** @return iterable<string, array{string, HttpResponse, string}> */
    public static function failures(): iterable
    {
        foreach (['sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'emby'] as $type) {
            $label = in_array($type, ['jellyfin', 'emby'], true) ? 'The media server' : ucfirst($type);
            foreach (Fixture::failures() as $name => [$response]) {
                $message = match ((string) $name) {
                    '401', '403' => "$label rejected the API key.",
                    'HTML', 'scalar' => "$label returned an unreadable response.",
                    '404' => "$label answered HTTP 404. Check the address, the port, and the URL base.",
                    '500' => "$label answered HTTP 500. The error is on its side or in a proxy in front of it.",
                    default => "$label could not be reached.",
                };
                yield "$type $name" => [$type, $response, $message];
            }
            $response = Fixture::response('[]');
            $response['error'] = 'Unexpected transport error';
            yield "$type error on 200" => [$type, $response, "$label could not be reached."];
        }
    }

    /** @param HttpResponse $response */
    #[DataProvider('failures')]
    public function testFailuresBecomeSafeMappingNotes(string $type, array $response, string $message): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [$response]);
        $result = $this->probe($fixture)->rootsFor(self::connection($type));

        self::assertSame(
            [[false, 'invalid_argument_failure', $message, null, 'warning', null], []],
            [Fixture::result($result), $fixture->diagnostics()],
        );
    }

    /** @return array<string, array{string}> */
    public static function keylessTypes(): array
    {
        return ['Servarr' => ['sonarr'], 'Plex' => ['plex'], 'Jellyfin' => ['jellyfin'], 'Emby' => ['emby']];
    }

    #[DataProvider('keylessTypes')]
    public function testAnEmptyKeySendsNoCredentialHeader(string $type): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);
        $result = $this->probe($fixture)->rootsFor(self::connection($type, '  '));

        self::assertSame([true, [self::request($type, '')]], [$result->isSuccess(), $fixture->requests]);
    }

    public function testAnExceptionLogsARedactedUrlAndReturnsAFailure(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), new RuntimeException('Transport unavailable'));
        $baseUrl = 'https://user:' . Fixture::SECRET . '@fixture.invalid';
        $result = $this->probe($fixture, $baseUrl)->rootsFor(self::connection('plex'));

        self::assertSame(
            [[false, 'invalid_argument_failure', 'Plex could not be reached.', null, 'warning', null],
                ['https://user:[redacted]@fixture.invalid/library/sections failed: Transport unavailable']],
            [Fixture::result($result), $fixture->diagnostics()],
        );
    }

    public function testMissingAddressesAndUnsupportedTypesDoNotRequestAnything(): void
    {
        $fixture = new Fixture(self::createStub(HttpClient::class), [Fixture::response()]);
        $missing = $this->probe($fixture, '')->rootsFor(self::connection('sonarr'));
        $unsupported = $this->probe($fixture)->rootsFor(self::connection('tdarr'));

        self::assertSame(
            [[false, 'invalid_argument_failure', 'This connection has no usable address.', 'ConnectionRootFolderProbe', 'notice', null],
                [true, null, 'No roots for this connection type.', 'ConnectionRootFolderProbe', 'debug', []], []],
            [Fixture::result($missing), Fixture::result($unsupported), $fixture->requests],
        );
    }

    /** A connection that needs no request keeps its answer and its place among the ones sent together. */
    public function testRootsForEachSendsTheRequestsTogetherInTheConnectionsOrder(): void
    {
        $plex = self::request('plex', Fixture::SECRET);
        $sonarr = self::request('sonarr', Fixture::SECRET);
        $client = $this->createMock(HttpClient::class);
        $client->expects(self::once())->method('getEach')->with(
            [['url' => $plex[1], 'headers' => $plex[2]], ['url' => $sonarr[1], 'headers' => $sonarr[2]]],
            ['connect_timeout' => 2, 'timeout' => SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS, 'log_failure' => false],
        )->willReturn([
            Fixture::response('{"MediaContainer":{"Directory":[{"Location":[{"path":"/media/Movies"}]}]}}'),
            Fixture::response('', 0, 'Operation timed out'),
        ]);
        $client->expects(self::never())->method('get');
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturn('https://fixture.invalid/base');

        $answers = ConnectionPorts::rootFolders($client, $registry, new SpyLogger())
            ->rootsForEach([self::connection('plex'), self::connection('tdarr'), self::connection('sonarr')], 2);

        self::assertSame(
            [[true, ['/media/Movies']], [true, []], [false, 'Sonarr could not be reached.']],
            array_map(static fn(Result $answer): array => [$answer->isSuccess(), $answer->isSuccess() ? $answer->getValue() : $answer->getMessage()], $answers),
        );
    }

    public function testRootsForEachWithNothingToSendSendsNothing(): void
    {
        $client = $this->createMock(HttpClient::class);
        $client->expects(self::never())->method('getEach');
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturn('https://fixture.invalid/base');
        $probe = ConnectionPorts::rootFolders($client, $registry, new SpyLogger());

        self::assertSame([[], 'No roots for this connection type.'], [$probe->rootsForEach([], 2), $probe->rootsForEach([self::connection('tdarr')], 2)[0]->getMessage()]);
    }

    private function probe(Fixture $fixture, string $baseUrl = 'https://fixture.invalid/base'): ConnectionRootFolderProbe
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturn($baseUrl);
        return ConnectionPorts::rootFolders($fixture->http, $registry, $fixture->logger);
    }

    private static function connection(string $type, string $apiKey = Fixture::SECRET): Connection
    {
        return new Connection('fixture', 'Fixture', $type, true, 'fixture.invalid', 0, true, '/base', $apiKey, '');
    }

    /** @return array<mixed> */
    private static function request(string $type, string $apiKey): array
    {
        $path = match ($type) {
            'sonarr', 'radarr' => '/api/v3/rootfolder',
            'lidarr' => '/api/v1/rootfolder',
            'plex' => '/library/sections',
            default => '/Library/VirtualFolders',
        };
        $headers = ['Accept: application/json'];
        if ($apiKey !== '') {
            $headers = match ($type) {
                'plex' => [...$headers, 'X-Plex-Token: ' . $apiKey],
                'jellyfin', 'emby' => [...$headers, 'Authorization: MediaBrowser Token="' . $apiKey . '"', 'X-Emby-Token: ' . $apiKey],
                default => [...$headers, 'X-Api-Key: ' . $apiKey],
            };
        }
        return ['get', 'https://fixture.invalid/base' . $path, $headers, [
            'connect_timeout' => SettingsRegistry::INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS,
            'timeout' => SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS,
            // The dialog shows the answer, so the HTTP client writes no line of its own.
            'log_failure' => false,
        ]];
    }
}
