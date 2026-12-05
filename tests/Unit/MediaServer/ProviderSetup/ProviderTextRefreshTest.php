<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\ProviderSetup;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Notify\PlexNotifyClient;
use App\Connections\Plex\Services\PlexSectionIndex;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ScanRequests;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Notify\MediaServerNotifyClients;
use App\MediaServer\Notify\RemovalLedgers;
use App\MediaServer\Notify\RequestPacer;
use App\MediaServer\Notify\ServerKeyReader;
use App\MediaServer\Notify\ServerKeys;
use App\MediaServer\ProviderSetup\ProviderAgentLibraries;
use App\MediaServer\ProviderSetup\ProviderTextRefresh;
use App\MediaServer\Repositories\MediaServerItemCopyRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Http\AnswersByUrlHttpClient;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A person's decision on Metadata Matches reaches Plex through a forced refresh of the title's
 * folder in each server whose library with the Tabularr Metadata Provider in its agent holds the
 * title, proved against a Plex stand-in that records every request it is sent.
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
     * The title's folder is refreshed with force in the section that holds it, whatever the
     * connection's Scan Requests choice says, because no file changed and a person asked.
     */
    public function testTheTitleIsRefreshedWithForceInTheServerThatTakesTheProvidersText(): void
    {
        $asked = $this->refresh(['plex' => ['7']], [['connection' => 'plex', 'libraryId' => '7', 'tmdbId' => '949', 'tvdbId' => '']])
            ->refresh(4, $this->root . '/media/Heat (1995)');

        self::assertSame(['Plex'], $asked);
        $refreshes = array_values(array_filter($this->plex->asked, static fn(string $url): bool => str_contains($url, '/refresh')));
        self::assertSame(['http://plex:32400/library/sections/7/refresh?path=%2Fsrv%2Fmedia%2FHeat+%281995%29&force=1'], $refreshes);
    }

    /** A server whose library that holds the title lacks the provider in its agent is asked nothing. */
    public function testAServerWhoseLibraryLacksTheProviderIsAskedNothing(): void
    {
        $refresh = $this->refresh(['plex' => ['8']], [['connection' => 'plex', 'libraryId' => '7', 'tmdbId' => '949', 'tvdbId' => '']]);

        self::assertSame([], $refresh->servers(4));
        self::assertSame([], $refresh->refresh(4, $this->root . '/media/Heat (1995)'));
        self::assertSame([], $this->plex->asked);
    }

    /** The IDs the server's items hold in those libraries come with each server, which say what it matched. */
    public function testEachServerComesWithTheIdsItsItemsHold(): void
    {
        $servers = $this->refresh(['plex' => ['7', '9']], [
            ['connection' => 'plex', 'libraryId' => '7', 'tmdbId' => '949', 'tvdbId' => ''],
            ['connection' => 'plex', 'libraryId' => '9', 'tmdbId' => '5000', 'tvdbId' => '81189'],
            ['connection' => 'jellyfin', 'libraryId' => '7', 'tmdbId' => '1', 'tvdbId' => '2'],
        ])->servers(4);

        self::assertCount(1, $servers);
        self::assertSame(['949', '5000'], $servers[0]['tmdbIds']);
        self::assertSame(['81189'], $servers[0]['tvdbIds']);
    }

    /**
     * @param array<string, list<string>> $held The libraries with the provider in their agent, by connection key.
     * @param list<array{connection: string, libraryId: string, tmdbId: string, tvdbId: string}> $items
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
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('findLibraryPathForPath')->willReturn(new LibraryPath($this->root . '/media', 'movies', 1, null, false, ['plex']));
        $config = self::createStub(Config::class);
        $runOptions = self::createStub(RunOptions::class);
        $config->method('runOptions')->willReturn($runOptions);
        $serverKeys = self::createStub(ServerKeyReader::class);
        $serverKeys->method('current')->willReturn(ServerKeys::group([$connection], static fn(): string => 'http://plex:32400', []));
        $sleeper = new RecordingSleeper();
        $logger = new SpyLogger();
        $plex = new PlexApiClient(self::createStub(LoggerInterface::class), $this->plex);
        $notifier = new MediaServerNotifier(
            $config,
            $runOptions,
            $libraries,
            $registry,
            new MediaServerNotifyClients(['plex' => new PlexNotifyClient($plex, new PlexSectionIndex($plex, self::createStub(ResultHandler::class), new SettableMonotonicClock()), $logger, self::createStub(ResultHandler::class))]),
            new RequestPacer($this->root . '/pacing', $logger, $sleeper->now(...), $sleeper->sleep(...)),
            self::createStub(MediaServerItemCopyRepository::class),
            new RemovalLedgers($this->root . '/owed', $logger),
            $logger,
            self::createStub(ResultHandler::class),
            $serverKeys,
        );
        $agentLibraries = self::createStub(ProviderAgentLibraries::class);
        $agentLibraries->method('held')->willReturn($held);
        $titles = self::createStub(MediaServerTitleRepository::class);
        $titles->method('itemsOfTitle')->willReturn(Result::successWithArray($items));

        return new ProviderTextRefresh($agentLibraries, $registry, $titles, $notifier, self::createStub(ResultHandler::class));
    }
}
