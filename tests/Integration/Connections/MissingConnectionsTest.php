<?php

declare(strict_types=1);

namespace Tests\Integration\Connections;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClear;
use App\Connections\Registry\ConnectionDataClearReason;
use App\Connections\Registry\ConnectionDataCount;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\MissingConnection;
use App\Connections\Registry\MissingConnections;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Health\HealthIssue;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\TitleTags\Sync\TagSyncScheduleStore;
use App\Web\Services\MissingConnectionsHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ClearsConnectionData;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** A connection config.json lost is not used and keeps its data until someone answers for it. */
final class MissingConnectionsTest extends TestCase
{
    use AssertsNotChecked;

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

    public function testAConnectionGoneFromTheFileKeepsItsDataAndIsNotUsed(): void
    {
        $this->sync([$this->connection(2), $this->connection(3), $this->connection(4)]);

        self::assertSame([], $this->owedClears($this->library, $this->logger), 'Nobody was asked.');
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
        self::assertCount(2, $this->rows('SELECT id FROM media_title_people'));
        self::assertSame(0, $this->repository()->getIdByConfigKey('plex_a')->getValue());
        $missing = $this->listed();
        self::assertSame([['plex_a', 'plex_a', 'Plex A', 'plex', 1234]], array_map(static fn(MissingConnection $found): array
            => [$found->configKey, $found->originalKey(), $found->connection->name, $found->connection->type, $found->connection->port], $missing));
        self::assertSame(['Titles' => 2, 'Credits' => 1], $this->counts($missing[0]));
        self::assertSame('', $missing[0]->connection->apiKey, 'A page reads this list.');
    }

    /** A config.json with no connections at all takes none of their data, and one that holds nothing asks nothing. */
    public function testAFileWithoutConnectionsKeepsTheDataOfEach(): void
    {
        $this->sync([]);

        self::assertSame([], $this->owedClears($this->library, $this->logger));
        self::assertSame(['plex_a', 'plex_b'], $this->missingKeys());
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
        self::assertSame([], $this->repository()->listConnections()->getValue());
    }

    public function testAddingItAgainKeepsItsDataAndWhatTheAppKnewOfIt(): void
    {
        $this->sync([$this->connection(2)]);
        $this->sync([$this->connection(1), $this->connection(2)]);

        self::assertSame([], $this->missingKeys());
        self::assertSame([], $this->owedClears($this->library, $this->logger));
        self::assertSame(1, $this->repository()->getIdByConfigKey('plex_a')->getValue());
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
        self::assertSame(['{"plex.machine_identifier":"a"}'], $this->column('SELECT properties_json FROM connections WHERE id = 1'));
    }

    /** The same file synced again neither forgets the mark nor counts twice. */
    public function testALaterSyncLeavesTheMark(): void
    {
        $this->sync([$this->connection(2)]);
        $before = $this->column('SELECT properties_json FROM connections WHERE id = 1');
        $this->write('DELETE FROM mediaserver_titles WHERE connection_id = 1');
        $this->sync([$this->connection(2)]);

        self::assertSame($before, $this->column('SELECT properties_json FROM connections WHERE id = 1'));
        self::assertSame(['plex_a'], $this->missingKeys());
    }

    public function testAConnectionDeletedOnPurposeBesideAMissingOneIsTheOnlyOneCleared(): void
    {
        $this->sync([$this->connection(3)], ['plex_b']);

        self::assertSame([[2, ConnectionDataClearReason::Deleted]], $this->owed());
        self::assertSame(['plex_a'], $this->missingKeys());
    }

    /** A clear a real deletion owes goes on through a sync of a file without the connection. */
    public function testAClearAlreadyOwedGoesOn(): void
    {
        $this->sync([$this->connection(2), $this->connection(3)], ['plex_a']);
        self::assertTrue($this->dataClears($this->library, $this->logger)->run($this->owedClears($this->library, $this->logger)[0], static fn(): bool => false)->isSuccess());
        $this->sync([$this->connection(2), $this->connection(3)]);

        self::assertSame([[1, ConnectionDataClearReason::Deleted]], $this->owed());
        self::assertSame([], $this->missingKeys());
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());
        self::assertSame([2], $this->column('SELECT DISTINCT connection_id FROM mediaserver_titles'));
    }

    /** Clear Data on a live connection that then goes missing is its answer already. */
    public function testAConnectionWhoseClearIsOwedIsNotAskedAboutAgain(): void
    {
        self::assertTrue($this->clearRepository($this->library, $this->logger)->owe(1, ConnectionDataClearReason::Cleared)->isSuccess());
        $this->sync([$this->connection(2)]);

        self::assertSame([], $this->missingKeys());
        self::assertSame([[1, ConnectionDataClearReason::Cleared]], $this->owed());
    }

    public function testClearDataAnswersForIt(): void
    {
        $this->sync([$this->connection(2)]);
        self::assertTrue($this->clearRepository($this->library, $this->logger)->owe(1, ConnectionDataClearReason::Deleted)->isSuccess());
        self::assertSame([], $this->missingKeys(), 'The answer is given once the clear is owed.');
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());

        self::assertSame([2], $this->column('SELECT DISTINCT connection_id FROM mediaserver_titles'));
        self::assertSame(['{}'], $this->column('SELECT properties_json FROM connections WHERE id = 1'));
        self::assertSame(['Ben'], $this->column('SELECT name FROM people'), 'Plex B holds the title of the cast that stays.');
        self::assertSame([], $this->rows('PRAGMA foreign_key_check'));
    }

    /** Clearing one Plex leaves the cast of a title a missing Plex holds. */
    public function testClearingAnotherServerLeavesTheCastOfATitleTheMissingOneHolds(): void
    {
        $this->write("INSERT INTO people (name, created_at, updated_at) VALUES ('Gone From Plex', :now, :now)");
        $this->write("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) SELECT 12, id, 'actor', :now, :now FROM people WHERE name = 'Gone From Plex'");
        $this->sync([$this->connection(2)]);
        self::assertTrue($this->clearRepository($this->library, $this->logger)->owe(2, ConnectionDataClearReason::Cleared)->isSuccess());
        self::assertTrue($this->runOwedClears($this->library, $this->logger)?->isSuccess());

        self::assertSame(['Ann', 'Ben', 'Gone From Plex'], $this->column('SELECT name FROM people ORDER BY name'));
    }

    /** A missing manager still answered for the titles of its kind, so clearing another one keeps the answers. */
    public function testClearingAnotherManagerKeepsTheAnswersOfTheKind(): void
    {
        $this->write("INSERT INTO connections (id, config_key, name, type) VALUES (6, 'sonarr_b', 'Sonarr B', 'sonarr')");
        $this->write("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (3, 'sonarr', '1', 'kept')");
        $this->write('INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (12, :now)');
        $this->sync([new Connection('sonarr_b', 'Sonarr B', 'sonarr', true, 'fixture.invalid', 1234, false, '', 'key', '')]);
        self::assertContains('sonarr', $this->missingKeys());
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
        $missing = $this->listed();
        self::assertSame(['plex_a@plex'], array_column($missing, 'configKey'));
        self::assertSame('plex_a', $missing[0]->originalKey());
        $jellyfin = $this->repository()->getIdByConfigKey('plex_a')->getValue();
        self::assertGreaterThan(4, $jellyfin, 'The new service has a row of its own.');
        self::assertSame(['plex_b'], $this->column('SELECT connection_config_key FROM runtime.connection_change_cursors'), 'The new service inherits no read position.');

        $this->sync([$this->connection(1), $this->connection(2)]);
        self::assertSame(1, $this->repository()->getIdByConfigKey('plex_a')->getValue());
        self::assertSame([], $this->missingKeys(), 'The other service held nothing.');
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
        self::assertSame(['Titles' => 2, 'Credits' => 1], $this->counts($this->listed()[0]));
        self::assertCount(3, $this->rows('SELECT id FROM mediaserver_titles'));
    }

    public function testATypeChangeWhileItsClearIsOwedAsksNothing(): void
    {
        self::assertTrue($this->clearRepository($this->library, $this->logger)->owe(1, ConnectionDataClearReason::Cleared)->isSuccess());
        $this->sync([new Connection('plex_a', 'Plex A', 'emby', true, 'fixture.invalid', 1234, false, '', 'key', ''), $this->connection(2)]);

        self::assertSame([], $this->missingKeys());
        self::assertSame([[1, ConnectionDataClearReason::Cleared]], $this->owed(), 'The row that stored the data is the one cleared.');
    }

    /** A save that added a connection again and was taken back leaves it missing, not deleted. */
    public function testASaveTakenBackLeavesItMissing(): void
    {
        $this->sync([$this->connection(2)]);
        $this->sync([$this->connection(1), $this->connection(2)]);
        $this->sync([$this->connection(2)], undoesDeletion: true);

        self::assertSame(['plex_a'], $this->missingKeys());
        self::assertSame([], $this->owedClears($this->library, $this->logger));
    }

    /** One deleted by name after it went missing is cleared as any deletion is. */
    public function testDeletingAMissingConnectionClearsIt(): void
    {
        $this->sync([$this->connection(2)]);
        $this->sync([$this->connection(2)], ['plex_a']);

        self::assertSame([[1, ConnectionDataClearReason::Deleted]], $this->owed());
        self::assertSame([], $this->missingKeys());
    }

    /** A retyped connection added again under a free key takes that key, and never one another row holds. */
    public function testAMissingConnectionTakesAFreeKeyAlone(): void
    {
        $this->sync([new Connection('plex_a', 'Plex A', 'emby', true, 'fixture.invalid', 1234, false, '', 'key', ''), $this->connection(2)]);
        $missing = $this->listed()[0];
        self::assertFalse($this->missing()->takeKey($missing, 'plex_b')->getValue());
        self::assertTrue($this->missing()->takeKey($missing, 'plex_c')->getValue());
        $this->sync([new Connection('plex_c', 'Plex C', 'plex', true, 'fixture.invalid', 1234, false, '', 'key', ''), $this->connection(2)]);

        self::assertSame(1, $this->repository()->getIdByConfigKey('plex_c')->getValue());
        self::assertSame([1, 2], $this->column('SELECT DISTINCT connection_id FROM mediaserver_titles ORDER BY 1'));
    }

    /** A failed count leaves the mark, and the next sync counts. */
    public function testAFailedCountKeepsTheMarkForTheNextSync(): void
    {
        self::assertTrue($this->repository()->syncFromConfig([$this->connection(2)])->isSuccess());
        $this->db->exec('ALTER TABLE mediaserver_labels RENAME TO gone_labels');
        self::assertTrue($this->missing()->settle([])->isFailure());
        self::assertContains('plex_a', $this->missingKeys());
        $this->db->exec('ALTER TABLE gone_labels RENAME TO mediaserver_labels');
        self::assertTrue($this->missing()->settle([])->isSuccess());

        self::assertSame(['Titles' => 2, 'Credits' => 1], $this->counts($this->listed()[0]));
    }

    public function testTheHealthIssueNamesEachConnectionAndWhatItHolds(): void
    {
        $check = new MissingConnectionsHealthCheck($this->missing(), new ResultHandler($this->logger));
        self::assertSame([], $check->issues());
        $this->sync([$this->connection(2)]);
        $issue = $this->issue($check);
        self::assertSame('A connection is missing from config.json', $issue->title);
        self::assertSame(
            'Tabularr does not use it and keeps its data: Plex A (Plex) with 2 titles.'
            . ' Add it again to use that data, or choose Clear Data on the Connections page.',
            $issue->message,
        );
        self::assertSame('/settings/connections', $issue->actionUrl);
        self::assertFalse($issue->dismissable);

        $this->sync([]);
        $issue = $this->issue($check);
        self::assertSame('2 connections are missing from config.json', $issue->title);
        self::assertStringContainsString('Plex A (Plex) with 2 titles; Plex B (Plex) with 1 title', $issue->message);
        self::assertStringContainsString('does not use them and keeps their data', $issue->message);

        $this->write("UPDATE connections SET name = 'Plex' WHERE id = 2");
        $this->write("UPDATE connections SET properties_json = json_set(properties_json, '$.\"config.missing\".counts', json('{\"Labels\":2,\"Nothing\":1}')) WHERE id = 2");
        self::assertStringContainsString(': Plex with 2 labels; Plex A (Plex)', $this->issue($check)->message, 'It names what it holds besides titles, and a service it is named after once.');

        $this->db->exec('ALTER TABLE connections RENAME TO gone_connections');
        self::assertNotChecked($check->issues(), MissingConnectionsHealthCheck::KEY);
    }

    private function issue(MissingConnectionsHealthCheck $check): HealthIssue
    {
        $issues = $check->issues();
        self::assertCount(1, $issues);

        return $issues[0];
    }

    /**
     * @param list<Connection> $connections
     * @param list<string> $deletedKeys
     */
    private function sync(array $connections, array $deletedKeys = [], bool $undoesDeletion = false): void
    {
        $synced = $this->repository()->syncFromConfig($connections, $deletedKeys, $undoesDeletion);
        self::assertTrue($synced->isSuccess(), $synced->getMessage());
        $settled = $this->missing()->settle($synced->getValue()['retyped_keys']);
        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertSame([], $this->rows('PRAGMA foreign_key_check'));
    }

    private function missing(): MissingConnections
    {
        $missing = $this->clearContainer($this->library, $this->logger)->get(MissingConnections::class);
        self::assertInstanceOf(MissingConnections::class, $missing);

        return $missing;
    }

    /** @return list<MissingConnection> */
    private function listed(): array
    {
        $listed = $this->missing()->list();
        self::assertTrue($listed->isSuccess(), $listed->getMessage());

        return $listed->getValue();
    }

    /** @return list<string> */
    private function missingKeys(): array
    {
        return array_column($this->listed(), 'configKey');
    }

    /** @return array<string, int> */
    private function counts(MissingConnection $missing): array
    {
        return array_column(array_map(static fn(ConnectionDataCount $count): array => ['kind' => $count->kind->name, 'count' => $count->count], $missing->counts), 'count', 'kind');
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
