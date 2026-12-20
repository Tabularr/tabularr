<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\InstallationId;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\MediaServerWatchHistories;
use App\MediaServer\WatchHistory\WatchDatabaseIdentityRepository;
use App\MediaServer\WatchHistory\WatchFileRepository;
use App\MediaServer\WatchHistory\WatchHistoryReach;
use App\MediaServer\WatchHistory\WatchHistoryRestorer;
use App\MediaServer\WatchHistory\WatchHistorySaver;
use App\MediaServer\WatchHistory\WatchHistoryServers;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchRestoreRunFactory;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;

/**
 * A series in the real schema, and a media server in memory that holds it.
 *
 * The series has four files in two seasons, and a fifth that holds two episodes. The server's
 * paths start at /data where the app's start at /tv.
 */
abstract class WatchHistoryDatabaseTest extends LibraryMutationDatabaseTest
{
    use PinsATemporaryDataRoot;

    /** @var list<ConnectionChange> */
    protected array $allowed = [];

    protected bool $enabled = true;

    protected string $address = '127.0.0.1';

    /** The connection's own name, which every reason a run gives names. */
    protected string $connectionName = 'Plex';

    /** The key the connection holds, which a test empties for a connection Tabularr cannot use. */
    protected string $key = 'owner-token';

    /** @var array<string, \App\Connections\Registry\ConnectionOutage> the connections the monitor holds unavailable, by id */
    protected array $outages = [];

    /** @var list<Connection> connections beside the one the series is on */
    protected array $others = [];

    protected const string NOW = '2026-11-24 12:00:00';

    /** The installation's name, which a new database makes anew. */
    protected string $installation = '0123456789abcdef';

    protected FakeWatchHistory $server;

    /** How long a restore waited before it read marks again, in microseconds. */
    protected int $waitedUs = 0;

    /** @var null|\Closure(): void what happens in each pause of that wait */
    protected ?\Closure $onWait = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pinTemporaryDataRoot();
        $this->server = new FakeWatchHistory();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex-1', 'Plex', 'plex')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Some Show', '/tv/Some Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([1, 2, 3] as $season) {
            $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1{$season}, 1, {$season}, '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach ([[1, 1], [1, 2], [2, 1], [2, 2]] as [$season, $number]) {
            $this->file(100 * $season + $number, $season, [$number], "S0{$season}E0{$number}.mkv");
        }
        $this->file(301, 3, [1, 2], 'S03E01-E02.mkv');
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
        parent::tearDown();
    }

    protected function saver(): WatchHistorySaver
    {
        return new WatchHistorySaver($this->histories(), StubConnectionRegistry::of([$this->connection()]), $this->watchFiles(), new WatchHistoryStore($this->logger), $this->databases(), new ResultHandler($this->logger));
    }

    protected function databases(): WatchDatabaseIdentityRepository
    {
        $installation = self::createStub(InstallationId::class);
        $installation->method('value')->willReturnCallback(fn(): Result => Result::successWithString($this->installation));

        return new WatchDatabaseIdentityRepository($this->main, $this->factory, $this->logger, $installation);
    }

    protected function restorer(): WatchHistoryRestorer
    {
        return new WatchHistoryRestorer($this->histories(), StubConnectionRegistry::of([$this->connection()]), $this->watchFiles(), new WatchHistoryStore($this->logger), $this->databases(), new WatchRestoreRunFactory(new ResultHandler($this->logger)), new ResultHandler($this->logger), function (int $microseconds): void {
            $this->waitedUs += $microseconds;
            if ($this->onWait !== null) {
                ($this->onWait)();
            }
        });
    }

    /** The waits of the servers, as kept with the connections of the test database. */
    protected function folderReadWait(): \App\MediaServer\Notify\ServerFolderReadWait
    {
        return new \App\MediaServer\Notify\ServerFolderReadWait(
            new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class)),
            new ResultHandler($this->logger),
        );
    }

    protected function servers(): WatchHistoryServers
    {
        $repository = new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class));

        $registry = new class (fn(): array => [$this->connection(), ...$this->others]) extends ConnectionRegistry {
            /** @param \Closure(): list<Connection> $now */
            public function __construct(private readonly \Closure $now) {}

            public function getConnection(?string $id): ?Connection
            {
                return array_find(($this->now)(), static fn(Connection $connection): bool => $connection->id === $id);
            }

            public function getConnections(): array
            {
                return ($this->now)();
            }

            public function getEnabledConnections(?string $type = null): array
            {
                return array_values(array_filter(($this->now)(), static fn(Connection $connection): bool => $connection->enabled));
            }
        };

        return new WatchHistoryServers($this->histories(), $registry, $repository, new WatchHistoryReach($this->histories(), $registry));
    }

    /** What the tasks ask before they read a server: the connection monitor's outages above. */
    protected function reach(): \App\Connections\Registry\ConnectionReach
    {
        return \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(\App\Config\Config::class), $this->outages);
    }

    protected function histories(): MediaServerWatchHistories
    {
        return new MediaServerWatchHistories(['plex' => $this->server]);
    }

    protected function watchFiles(): WatchFileRepository
    {
        return new WatchFileRepository($this->main, $this->factory, $this->logger);
    }

    /** The local folder the server's /data maps to, which a test that needs the series' folder on disk points at a temporary folder. */
    protected string $localRoot = '/tv';

    /** The folder the server's own paths start with, which a test of a server on Windows sets to a drive's folder. */
    protected string $remoteRoot = '/data';

    protected function connection(): Connection
    {
        return new Connection('plex-1', $this->connectionName, 'plex', $this->enabled, $this->address, 32400, false, '', $this->key, '', [['remote' => $this->remoteRoot, 'local' => $this->localRoot]], allowedChanges: $this->allowed);
    }

    /** @param list<int> $numbers */
    protected function file(int $id, int $season, array $numbers, string $name): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ($numbers as $position => $number) {
            $entryId = 10 * $id + $position;
            $remoteId = 5000 + $id + $position;
            $place = $position + 1;
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$entryId}, 1{$season}, 1, {$number}, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entryId}, {$id}, 1, {$place}, '" . self::NOW . "')");
            $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, created_at, updated_at) VALUES ({$entryId}, 2, 'plex', '{$remoteId}', '" . self::NOW . "', '" . self::NOW . "')");
            $this->server->add((string) $remoteId, '/data/Some Show/' . $name, $season, $number, 'Episode ' . $number);
        }
        $this->dbFile($id, $id, $name, 5000 + $id);
    }

    protected function dbFile(int $id, int $itemId, string $name, int $remoteId): void
    {
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$id}, {$itemId}, '/tv/Some Show/{$name}', '{$name}', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_id, remote_file_id, created_at, updated_at)
            VALUES ({$id}, 2, 'plex', '{$remoteId}', 'part-{$id}', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** Says which of a provider's episodes a file's first episode is, as the map would. */
    protected function match(int $fileId, string $providerId): void
    {
        $this->exec("INSERT OR REPLACE INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, created_at, updated_at)
            VALUES ({$fileId}0, 'themoviedb', 'sure', '{$providerId}', '[\"{$providerId}\"]', '" . self::NOW . "', '" . self::NOW . "')");
    }
}
