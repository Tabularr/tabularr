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
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/**
 * A save of the connections keeps the data of every connection it does not delete by name, and a
 * key that another service takes keeps the data of the service that had it.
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
        self::assertSame([], $this->missingKeys());
    }

    /** A save of no connections at all deletes none of them. */
    public function testASaveOfNoConnectionsKeepsEachOne(): void
    {
        $this->sync([]);

        self::assertSame([], $this->owedClears($this->library, $this->logger));
        self::assertSame([], $this->missingKeys());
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
        self::assertSame(['plex_a@plex'], $this->missingKeys());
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
        self::assertContains('sonarr@sonarr', $this->missingKeys());
        self::assertTrue($this->clearRepository($this->library, $this->logger)->owe(6, ConnectionDataClearReason::Cleared)->isSuccess());
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());

        self::assertSame([12], $this->column('SELECT media_title_id FROM mediamanager_title_absences'));
    }

    /**
     * A type changed by hand keeps the old service's data under its own row, and the new service starts
     * with none. The old service is out of use while it is missing, so the save records it, and the
     * titles it holds owe a merge once the run reads the record.
     */
    public function testATypeChangedByHandKeepsTheDataAndChangingItBackBringsItBack(): void
    {
        $this->write("INSERT INTO runtime.connection_change_cursors (connection_config_key, since, seen_json, state_json, read_at) VALUES ('plex_a', 1, '[]', '{}', :now), ('plex_b', 1, '[]', '{}', :now)");
        $retyped = new Connection('plex_a', 'Plex A', 'jellyfin', true, 'fixture.invalid', 1234, false, '', 'key', '');
        $this->sync([$retyped, $this->connection(2)]);

        self::assertSame([], $this->owedClears($this->library, $this->logger));
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
        self::assertSame([1], $this->column('SELECT connection_id FROM connection_owed_title_merges'), 'The save records the missing Plex alone.');
        $owed = $this->clearContainer($this->library, $this->logger)->get(MediaTitleOwedMergeRepository::class);
        self::assertInstanceOf(MediaTitleOwedMergeRepository::class, $owed);
        self::assertTrue($owed->oweRecordedConnections()->isSuccess());
        self::assertSame([10, 11], $this->column('SELECT media_title_id FROM media_title_owed_merges ORDER BY media_title_id'), 'The missing Plex is out of use, so the titles it holds are merged without its rows.');
        self::assertSame(['plex_a@plex'], $this->missingKeys());
        $jellyfin = $this->repository()->getIdByConfigKey('plex_a')->getValue();
        self::assertGreaterThan(4, $jellyfin, 'The new service has a row of its own.');
        self::assertSame(['plex_b'], $this->column('SELECT connection_config_key FROM runtime.connection_change_cursors'), 'The new service inherits no read position.');

        $this->sync([$this->connection(1), $this->connection(2)]);
        self::assertSame(1, $this->repository()->getIdByConfigKey('plex_a')->getValue());
        self::assertSame(['plex_a@jellyfin'], $this->missingKeys(), 'The other service keeps its own row under the key it was given.');
        self::assertSame(['plex_a@jellyfin'], $this->column('SELECT config_key FROM connections WHERE id = ' . $jellyfin));

        $this->sync([$retyped, $this->connection(2)]);
        self::assertSame($jellyfin, $this->repository()->getIdByConfigKey('plex_a')->getValue(), 'Its row is used again.');
        self::assertSame(['plex_a@plex'], $this->missingKeys());
    }

    /** Adding a missing connection's key again as another service keeps the old service's data too. */
    public function testAMissingKeyThatNamesAnotherServiceKeepsItsData(): void
    {
        $this->sync([$this->connection(2)]);
        $this->sync([new Connection('plex_a', 'Plex A', 'emby', true, 'fixture.invalid', 1234, false, '', 'key', ''), $this->connection(2)]);

        self::assertSame(['plex_a@plex'], $this->missingKeys());
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
    }

    public function testATypeChangeWhileItsClearIsOwedAsksNothing(): void
    {
        self::assertTrue($this->clearRepository($this->library, $this->logger)->owe(1, ConnectionDataClearReason::Cleared)->isSuccess());
        $this->sync([new Connection('plex_a', 'Plex A', 'emby', true, 'fixture.invalid', 1234, false, '', 'key', ''), $this->connection(2)]);

        self::assertSame([], $this->missingKeys());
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

    /** @return list<string> the keys of the rows another service's key took, which keep their data */
    private function missingKeys(): array
    {
        return array_map(Cast::toString(...), $this->column('SELECT config_key FROM connections c WHERE ' . MissingConnectionSql::isMissing('c') . ' ORDER BY config_key'));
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

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): mixed => array_values($row)[0], $this->rows($sql));
    }
}
