<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\ProviderSetup;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient;
use App\Connections\Plex\ProviderSetup\PlexProviderAgentLibraries;
use App\Connections\Plex\ProviderSetup\PlexProviderSetup;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ScanRequests;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\ProviderSetup\MediaServerProviderSetups;
use App\MediaServer\ProviderSetup\ProviderAgentLibraries;
use App\MediaServer\ProviderSetup\ProviderTextRefresh;
use App\MediaServer\ProviderSetup\ProviderTextServers;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\AnswersByUrlHttpClient;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A person's decision on Metadata Matches reaches Plex through a metadata refresh of the title's own
 * item by its rating key in each server whose library with the Tabularr Metadata Provider in its
 * agent holds the title, and through no library scan and no metadata refresh of a library, proved
 * against a Plex stand-in that records every request it is sent.
 *
 * Mirrors: src/MediaServer/ProviderSetup/ProviderTextRefresh.php
 */
final class ProviderTextRefreshTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    private AnswersByUrlHttpClient $plex;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('provider-text-refresh');
        mkdir($this->root . '/media/Heat (1995)', 0777, true);
        $this->plex = new AnswersByUrlHttpClient(static fn(string $url): array => str_contains($url, '/library/sections?') || str_ends_with($url, '/library/sections')
            ? AnswersByUrlHttpClient::json(200, ['MediaContainer' => ['Directory' => [['key' => '7', 'Location' => [['path' => '/srv/media']]], ['key' => '8', 'Location' => [['path' => '/srv/other']]]]]])
            : ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => '']);
    }

    /**
     * The title's item is sent a metadata refresh by its rating key, whatever the connection's Scan
     * Requests choice says, because no file changed and a person asked. Nothing else is sent.
     */
    public function testTheTitlesItemIsSentAMetadataRefreshByItsRatingKey(): void
    {
        $asked = $this->refresh(['plex' => ['7']], [['connection' => 'plex', 'libraryId' => '7', 'remoteId' => '4412', 'tmdbId' => '949', 'tvdbId' => '']])
            ->refresh(4);

        self::assertSame(['Plex'], $asked);
        self::assertSame(['http://plex:32400/library/metadata/4412/refresh'], $this->plex->asked);
    }

    /** A server whose library that holds the title lacks the provider in its agent is asked nothing. */
    public function testAServerWhoseLibraryLacksTheProviderIsAskedNothing(): void
    {
        $refresh = $this->refresh(['plex' => ['8']], [['connection' => 'plex', 'libraryId' => '7', 'remoteId' => '4412', 'tmdbId' => '949', 'tvdbId' => '']]);

        self::assertSame([], $refresh->refresh(4));
        self::assertSame([], $this->plex->asked);
    }

    /**
     * @param array<string, list<string>> $held The libraries with the provider in their agent, by connection key.
     * @param list<array{connection: string, libraryId: string, remoteId: string, tmdbId: string, tvdbId: string}> $items
     */
    private function refresh(array $held, array $items): ProviderTextRefresh
    {
        $connection = new Connection(
            id: 'plex',
            name: 'Plex',
            type: 'plex',
            enabled: true,
            address: 'plex',
            port: 32400,
            ssl: false,
            baseUrl: '',
            apiKey: 'token',
            webUrl: '',
            pathMappings: [['remote' => '/srv/media', 'local' => $this->root . '/media']],
            scanRequests: ScanRequests::Off,
        );
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn([$connection]);
        $registry->method('getConnection')->willReturnCallback(static fn(?string $id): ?Connection => $id === 'plex' ? $connection : null);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://plex:32400');
        $plex = new PlexApiClient(self::createStub(LoggerInterface::class), $this->plex);
        $setup = new PlexProviderSetup($plex, new PlexMetadataAgentClient($this->plex), new PlexProviderAgentLibraries(new PlexMetadataAgentClient($this->plex)), self::createStub(ResultHandler::class));
        $agentLibraries = self::createStub(ProviderAgentLibraries::class);
        $agentLibraries->method('held')->willReturn($held);
        $titles = self::createStub(MediaServerTitleRepository::class);
        $titles->method('itemsOfTitle')->willReturn(Result::successWithArray($items));

        return new ProviderTextRefresh(
            new ProviderTextServers($agentLibraries, $registry, $titles, self::createStub(ResultHandler::class)),
            new MediaServerProviderSetups(['plex' => $setup]),
            $registry,
            self::createStub(ResultHandler::class),
        );
    }
}
