<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClear;
use App\Connections\Registry\ConnectionDataClearReason;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\MissingConnectionSql;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\TitleTags\Sync\TagSyncScheduleStore;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ClearsConnectionData;
use Tests\Support\OwedWorkViews;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/**
 * A save of the connections keeps the data of every connection it does not delete by name, and a
 * key that another service takes keeps the service that had it, turned off and with its data, as
 * a connection Settings lists, so nothing stays that a person can neither see nor remove.
 */
final class ConnectionSavesKeepDataTest extends TestCase
{
    use ClearsConnectionData;
    use CreatesMigratedJobDatabase;

    private const string NOW = '2026-11-23 00:00:00';

    private SqliteStatementRunner $runner;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->enableExceptions(false);
        $this->runner = (new SqliteRunnerFactory())->createStatementRunner($this->db, $this->logger);
        $this->write("INSERT INTO connections (id, config_key, name, type, address, port, api_key, properties_json) VALUES
            (1, 'plex_a', 'Plex A', 'plex', 'fixture.invalid', 1234, 'key', '{\"plex.machine_identifier\":\"a\"}'),
            (2, 'plex_b', 'Plex B', 'plex', 'fixture.invalid', 1234, 'key', '{}'),
            (3, 'sonarr', 'Sonarr', 'sonarr', 'fixture.invalid', 1234, 'key', '{}'),
            (4, 'tdarr', 'Tdarr', 'tdarr', 'fixture.invalid', 1234, 'key', '{}')");
        foreach ([10, 11, 12] as $title) {
            $this->write("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$title}, '/tv/{$title}', 'series', :now, :now)");
        }
        foreach ([[10, 1], [11, 1], [11, 2]] as [$title, $connection]) {
            $this->write("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES ({$title}, {$connection}, 'plex', 'r{$title}', :now, :now)");
        }
        foreach (['Ann' => 10, 'Ben' => 11] as $name => $title) {
            $this->write("INSERT INTO people (name, created_at, updated_at) VALUES ('{$name}', :now, :now)");
            $this->write("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) SELECT {$title}, id, 'actor', :now, :now FROM people WHERE name = '{$name}'");
        }
        OwedWorkViews::create($this->db);
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** A save that leaves a connection out leaves it as it is, because a connection leaves only by Delete Connection. */
    public function testAConnectionLeftOutOfASaveStaysInUseWithItsData(): void
    {
        $this->sync([$this->connection(2), $this->connection(3), $this->connection(4)]);

        self::assertSame([], $this->owedClears($this->library, $this->logger), 'Nobody was asked.');
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
        self::assertCount(2, $this->rows('SELECT id FROM media_title_people'));
        self::assertSame(1, $this->repository()->getIdByConfigKey('plex_a')->getValue());
        self::assertSame([], $this->keptKeys());
        self::assertSame([], $this->hiddenRows());
    }

    /** A save of no connections at all deletes none of them. */
    public function testASaveOfNoConnectionsKeepsEachOne(): void
    {
        $this->sync([]);

        self::assertSame([], $this->owedClears($this->library, $this->logger));
        self::assertSame([], $this->keptKeys());
        self::assertSame([], $this->hiddenRows());
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
        self::assertCount(4, $this->repository()->listConnections()->getValue());
    }

    public function testAConnectionDeletedOnPurposeIsTheOnlyOneCleared(): void
    {
        $this->sync([$this->connection(3)], ['plex_b']);

        self::assertSame([[2, ConnectionDataClearReason::Deleted]], $this->owed());
        self::assertSame(1, $this->repository()->getIdByConfigKey('plex_a')->getValue(), 'A connection the save left out stays.');
    }

    /** A clear a deletion owes goes on through a later save without the connection. */
    public function testAClearAlreadyOwedGoesOn(): void
    {
        $this->sync([$this->connection(2), $this->connection(3)], ['plex_a']);
        self::assertTrue($this->dataClears($this->library, $this->logger)->run($this->owedClears($this->library, $this->logger)[0], static fn(): bool => false)->isSuccess());
        $this->sync([$this->connection(2), $this->connection(3)]);

        self::assertSame([[1, ConnectionDataClearReason::Deleted]], $this->owed());
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());
        self::assertSame([2], $this->column('SELECT DISTINCT connection_id FROM mediaserver_titles'));
    }

    /** Clearing one Plex leaves the cast of a title a Plex whose key another service took holds. */
    public function testClearingAnotherServerLeavesTheCastOfATitleTheMissingOneHolds(): void
    {
        $this->write("INSERT INTO people (name, created_at, updated_at) VALUES ('Gone From Plex', :now, :now)");
        $this->write("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) SELECT 12, id, 'actor', :now, :now FROM people WHERE name = 'Gone From Plex'");
        $this->sync([new Connection('plex_a', 'Plex A', 'emby', true, 'fixture.invalid', 1234, false, '', 'key', ''), $this->connection(2)]);
        self::assertSame(['plex_a-plex'], $this->keptKeys());
        self::assertTrue($this->clearRepository($this->library, $this->logger)->owe(2, ConnectionDataClearReason::Cleared)->isSuccess());
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());

        self::assertSame(['Ann', 'Ben', 'Gone From Plex'], $this->column('SELECT name FROM people ORDER BY name'));
    }

    /** A manager whose key another service took still answered for the titles of its kind, so clearing another one keeps the answers. */
    public function testClearingAnotherManagerKeepsTheAnswersOfTheKind(): void
    {
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES (6, 'sonarr_b', 'Sonarr B', 'sonarr')");
        $this->write("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (3, 'sonarr', '1', 'kept')");
        $this->write('INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (12, :now)');
        $this->sync([new Connection('sonarr', 'Sonarr', 'radarr', true, 'fixture.invalid', 1234, false, '', 'key', ''), new Connection('sonarr_b', 'Sonarr B', 'sonarr', true, 'fixture.invalid', 1234, false, '', 'key', '')]);
        self::assertContains('sonarr-sonarr', $this->keptKeys());
        self::assertTrue($this->clearRepository($this->library, $this->logger)->owe(6, ConnectionDataClearReason::Cleared)->isSuccess());
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());

        self::assertSame([12], $this->column('SELECT media_title_id FROM mediamanager_title_absences'));
    }

    /**
     * A type changed by an import keeps the old service's data under its own row, turned off, and the
     * new service starts with none. The old service is out of use while it is off, so the save
     * records it, and the titles it holds owe a merge once the run reads the record.
     */
    public function testATypeChangedByHandKeepsTheDataAndChangingItBackBringsItBack(): void
    {
        $this->write("INSERT INTO runtime.connection_change_cursors (connection_config_key, since, seen_json, state_json, read_at) VALUES ('plex_a', 1, '[]', '{}', :now), ('plex_b', 1, '[]', '{}', :now)");
        $retyped = new Connection('plex_a', 'Plex A', 'jellyfin', true, 'fixture.invalid', 1234, false, '', 'key', '');
        $this->sync([$retyped, $this->connection(2)]);

        self::assertSame([], $this->owedClears($this->library, $this->logger));
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
        self::assertSame([1], $this->column('SELECT connection_id FROM owed_connection_title_merges'), 'The save records the Plex it turned off alone.');
        $owed = $this->clearContainer($this->library, $this->logger)->get(MediaTitleOwedMergeRepository::class);
        self::assertInstanceOf(MediaTitleOwedMergeRepository::class, $owed);
        self::assertTrue($owed->oweRecordedConnections()->isSuccess());
        self::assertSame([10, 11], $this->column('SELECT media_title_id FROM owed_title_merges ORDER BY media_title_id'), 'The Plex turned off is out of use, so the titles it holds are merged without its rows.');
        self::assertSame(['plex_a-plex'], $this->keptKeys());
        self::assertSame([['plex_a-plex', 'Plex A (Plex)', 0]], $this->tuples("SELECT config_key, name, enabled FROM connections WHERE id = 1 AND deleted_at IS NULL"), 'The old service is a connection Settings lists, turned off, under a name of its own.');
        $jellyfin = $this->repository()->getIdByConfigKey('plex_a')->getValue();
        self::assertGreaterThan(4, $jellyfin, 'The new service has a row of its own.');
        self::assertSame(['plex_b'], $this->column('SELECT connection_config_key FROM runtime.connection_change_cursors'), 'The new service inherits no read position.');

        $this->sync([$this->connection(1), $this->connection(2)]);
        self::assertSame(1, $this->repository()->getIdByConfigKey('plex_a')->getValue());
        self::assertSame(['plex_a-jellyfin'], $this->keptKeys(), 'The other service keeps its own row under a key of its own.');
        self::assertSame([['plex_a-jellyfin', 'Plex A (Jellyfin)', 0]], $this->tuples('SELECT config_key, name, enabled FROM connections WHERE deleted_at IS NULL AND id = ' . $jellyfin));
        self::assertSame([['plex_a', 'Plex A', 1]], $this->tuples('SELECT config_key, name, enabled FROM connections WHERE id = 1'), 'The old service takes its key, its name, and its place back.');

        $this->sync([$retyped, $this->connection(2)]);
        self::assertSame($jellyfin, $this->repository()->getIdByConfigKey('plex_a')->getValue(), 'Its row is used again.');
        self::assertSame(['plex_a-plex'], $this->keptKeys());
        self::assertSame([], $this->hiddenRows());
    }

    /** A key a save left out and an import then names as another service keeps the old service and its data. */
    public function testAKeyLeftOutThatNamesAnotherServiceKeepsItsData(): void
    {
        $this->sync([$this->connection(2)]);
        $this->sync([new Connection('plex_a', 'Plex A', 'emby', true, 'fixture.invalid', 1234, false, '', 'key', ''), $this->connection(2)]);

        self::assertSame(['plex_a-plex'], $this->keptKeys());
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
        self::assertSame([], $this->hiddenRows());
    }

    /** The save names each connection it turned off, with the name Settings lists it by now. */
    public function testASaveNamesTheConnectionsItTurnedOff(): void
    {
        $synced = $this->repository()->syncFromConfig([new Connection('plex_a', 'Plex A', 'emby', true, 'fixture.invalid', 1234, false, '', 'key', ''), $this->connection(2)]);

        self::assertTrue($synced->isSuccess(), $synced->getMessage());
        self::assertSame([['from' => 'Plex A', 'as' => 'Plex A (Plex)']], $synced->getValue()['kept']);
    }

    /**
     * Every connection an earlier version kept out of sight, marked missing from config.json or under
     * a key that joins its own and its type with `@`, comes back turned off with its data and a key
     * and a name of its own, while a connection a person deleted or cleared stays as it is.
     */
    public function testConnectionsAnEarlierVersionHidComeBackTurnedOff(): void
    {
        $this->write("INSERT INTO connections (id, config_key, name, type, enabled, deleted_at, properties_json) VALUES
            (20, 'gone', 'Gone', 'sonarr', 1, :now, '{\"config.missing\":{\"counts\":{\"Titles\":3}}}'),
            (21, 'plex_b@plex', 'Plex B', 'plex', 1, :now, '{\"config.missing\":{}}'),
            (22, 'sonarr@radarr', 'Sonarr', 'radarr', 1, :now, '{}'),
            (23, 'deleted', 'Deleted', 'radarr', 1, :now, '{}')");
        $this->write("UPDATE connections SET type = 'jellyfin' WHERE id = 2");
        $this->write('UPDATE mediaserver_titles SET connection_id = 21 WHERE connection_id = 2');

        $brought = $this->repository()->bringBackHidden();

        self::assertTrue($brought->isSuccess(), $brought->getMessage());
        self::assertSame([['from' => 'Gone', 'as' => 'Gone'], ['from' => 'Plex B', 'as' => 'Plex B (Plex)']], $brought->getValue());
        self::assertSame([
            [20, 'gone', 'Gone', 0, null],
            [21, 'plex_b-plex', 'Plex B (Plex)', 0, null],
            [22, 'sonarr@radarr', 'Sonarr', 1, self::NOW],
            [23, 'deleted', 'Deleted', 1, self::NOW],
        ], $this->tuples('SELECT id, config_key, name, enabled, deleted_at FROM connections WHERE id >= 20 ORDER BY id'), 'A row a person cleared or deleted stays as it was.');
        self::assertSame([], $this->hiddenRows());
        self::assertSame([11], $this->column('SELECT media_title_id FROM mediaserver_titles WHERE connection_id = 21'), 'The data stays with the connection.');
        self::assertSame([], $this->repository()->bringBackHidden()->getValue(), 'A second start finds nothing.');
    }

    public function testATypeChangeWhileItsClearIsOwedAsksNothing(): void
    {
        self::assertTrue($this->clearRepository($this->library, $this->logger)->owe(1, ConnectionDataClearReason::Cleared)->isSuccess());
        $this->sync([new Connection('plex_a', 'Plex A', 'emby', true, 'fixture.invalid', 1234, false, '', 'key', ''), $this->connection(2)]);

        self::assertSame(['plex_a-plex'], $this->keptKeys(), 'The row whose data is being cleared stays a connection a person can see and delete.');
        self::assertSame([[1, ConnectionDataClearReason::Cleared]], $this->owed(), 'The row that stored the data is the one cleared.');
    }

    /**
     * @param list<Connection> $connections
     * @param list<string> $deletedKeys
     */
    private function sync(array $connections, array $deletedKeys = [], bool $undoesDeletion = false): void
    {
        $synced = $this->repository()->syncFromConfig($connections, $deletedKeys, $undoesDeletion);
        self::assertTrue($synced->isSuccess(), $synced->getMessage());
        self::assertSame([], $this->rows('PRAGMA foreign_key_check'));
    }

    /** @return list<string> the keys of the live, turned off rows whose key another service took, which keep their data */
    private function keptKeys(): array
    {
        return array_map(Cast::toString(...), $this->column("SELECT config_key FROM connections WHERE deleted_at IS NULL AND enabled = 0 AND json_extract(properties_json, '$.\"config.kept_from\"') IS NOT NULL ORDER BY config_key"));
    }

    /** @return list<mixed> the rows no page shows that still hold their data, which must be none */
    private function hiddenRows(): array
    {
        return $this->column("SELECT id FROM connections c WHERE " . MissingConnectionSql::isMissing('c') . " OR (c.deleted_at IS NULL AND instr(c.config_key, '@') > 0)");
    }

    /** @return list<array{int, ConnectionDataClearReason}> */
    private function owed(): array
    {
        return array_map(static fn(ConnectionDataClear $clear): array => [$clear->connectionId, $clear->reason], $this->owedClears($this->library, $this->logger));
    }

    private function repository(): ConnectionRepository
    {
        $container = $this->clearContainer($this->library, $this->logger);
        $schedules = self::createStub(TagSyncScheduleStore::class);
        $schedules->method('remove')->willReturn(Result::success());
        $container->set(TagSyncScheduleStore::class, $schedules);
        $repository = $container->get(ConnectionRepository::class);
        self::assertInstanceOf(ConnectionRepository::class, $repository);

        return $repository;
    }

    private function connection(int $id): Connection
    {
        [$key, $name, $type] = match ($id) {
            1 => ['plex_a', 'Plex A', 'plex'],
            2 => ['plex_b', 'Plex B', 'plex'],
            3 => ['sonarr', 'Sonarr', 'sonarr'],
            default => ['tdarr', 'Tdarr', 'tdarr'],
        };

        return new Connection($key, $name, $type, true, 'fixture.invalid', 1234, false, '', 'key', '');
    }

    private function write(string $sql): void
    {
        $result = $this->runner->execute($sql, str_contains($sql, ':now') ? [':now' => [self::NOW, SQLITE3_TEXT]] : [], 'fixture write');
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->runner->fetchAll($sql, [], 'fixture read');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @return list<list<mixed>> each row's values in the order the statement names them */
    private function tuples(string $sql): array
    {
        return array_map(array_values(...), $this->rows($sql));
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): mixed => array_values($row)[0], $this->rows($sql));
    }
}
