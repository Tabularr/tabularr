<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V99TitleTagSyncTables;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * V99 adds the tag sync tables and pins every tag link to one connection.
 *
 * The v98 shape comes from the v81 fixture walked through the real steps before V99, and the
 * step runs against a real SQLite engine with foreign keys on.
 */
final class V99TitleTagSyncTablesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-09-27 00:00:00';

    private MigrationFailureConnection $db;

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() < 99) {
                self::assertTrue($this->applyStep($step)->isSuccess(), $step::class);
            }
        }

        $now = self::NOW;
        $this->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES
            (1, 'A', '/a', '{$now}', '{$now}'), (2, 'B', '/b', '{$now}', '{$now}'),
            (3, 'C', '/c', '{$now}', '{$now}'), (4, 'D', '/d', '{$now}', '{$now}')");
        $this->exec("INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at) VALUES
            (1, 'one', 'One', 'one', '{$now}', '{$now}'), (2, 'two', 'Two', 'two', '{$now}', '{$now}')");
    }

    /** A contended transaction reports the SQLite error and restores both connection pragmas. */
    public function testBeginContentionKeepsTheSQLiteDiagnosticAndRestoresPragmas(): void
    {
        $path = $this->createTemporaryDirectory('v99-begin') . '/library.db';
        $db = new SqliteConnection($path);
        $holder = new SqliteConnection($path);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        self::assertTrue($db->exec('PRAGMA foreign_keys = ON'));
        self::assertTrue($db->exec('PRAGMA legacy_alter_table = OFF'));
        self::assertTrue($holder->exec('BEGIN IMMEDIATE'));
        try {
            $result = (new V99TitleTagSyncTables())->apply($db, new SchemaDdlOperations($library, $logger), $logger);

            self::assertTrue($result->isDatabaseFailure());
            self::assertStringContainsString('Could not begin the tag sync migration: database is locked', $result->getMessage());
            self::assertSame(1, $db->querySingle('PRAGMA foreign_keys'));
            self::assertSame(0, $db->querySingle('PRAGMA legacy_alter_table'));
            self::assertTrue($holder->exec('ROLLBACK'));
            self::assertTrue($db->exec('BEGIN IMMEDIATE'));
            self::assertTrue($db->exec('ROLLBACK'));
        } finally {
            $holder->close();
            $db->close();
        }
    }

    /** Failed statements leave every schema object and row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->connection(1, 'sonarr');
        $this->link(1, 'sonarr', 'inbound', 1, '5', 'One', 1);
        $this->assignment(1, 1, 1);
        $this->db->exec('PRAGMA user_version = 98');
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V99TitleTagSyncTables())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        if ($statement !== 'BEGIN IMMEDIATE') {
            self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'exec-1' => ['exec', 'CREATE TABLE tag_mappings_next'];
        yield 'prepare-2' => ['prepare', 'INSERT INTO sqlite_sequence'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsNinetyNine(): void
    {
        self::assertSame(99, (new V99TitleTagSyncTables())->targetVersion());
    }

    public function testALinkWithNoConnectionIsPinnedToTheConnectionWhoseCatalogHoldsItsKey(): void
    {
        $this->connection(1, 'sonarr');
        $this->connection(2, 'radarr');
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES
            (1, 'sonarr', '208', 'dont-encode'), (2, 'radarr', '208', 'other')");
        $this->link(1, 'sonarr', 'bidirectional', null, '208', 'Test', 1);
        $this->assignment(1, 1, 1);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['1|1|208|dont-encode|bidirectional|1|1'], $this->links());
        self::assertSame(['1|1|mapping:1'], $this->assignments());
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM pragma_table_info('tag_mappings') WHERE name IN ('provider', 'remote_label')"));
    }

    public function testTwoConnectionsWithCollidingTagIdsEachGetTheirOwnLinkAndTheirOwnTitles(): void
    {
        $this->connection(1, 'sonarr');
        $this->connection(2, 'sonarr');
        // Tag id 5 exists on both instances and names a different tag on each.
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES
            (1, 'sonarr', '5', 'anime'), (2, 'sonarr', '5', 'kids')");
        $this->satellite('mediamanager_titles', 1, 1);
        $this->satellite('mediamanager_titles', 2, 2);
        $this->link(7, 'sonarr', 'inbound', null, '5', '', 1);
        $this->assignment(1, 1, 7);
        $this->assignment(2, 1, 7);
        $this->assignment(3, 1, 7);
        $this->push(7, 2);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['7|1|5|anime|inbound|1|1', '8|2|5|kids|inbound|1|1'], $this->links());
        // Title 1 is on the first instance and title 2 on the second. Title 3 is on neither,
        // so nothing says which it came from and it stays with the link that kept the id.
        self::assertSame(['1|1|mapping:7', '2|1|mapping:8', '3|1|mapping:7'], $this->assignments());
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM tag_pushes'));
    }

    public function testAKeyTheCatalogKnowsByNameBecomesItsIdAndTheLinksItJoinsCollapseIntoTheOlder(): void
    {
        $this->connection(1, 'sonarr');
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES (1, 'sonarr', '12', 'anime')");
        $this->satellite('mediamanager_titles', 1, 1);
        $this->satellite('mediamanager_titles', 2, 1);
        $this->link(3, 'sonarr', 'inbound', 1, '12', '', 1, '2026-01-01 00:00:00');
        $this->link(4, 'sonarr', 'outbound', 1, 'Anime', '', 2, '2026-02-01 00:00:00');
        $this->assignment(1, 1, 3);
        $this->assignment(2, 2, 4);
        $this->push(3, 1);
        $this->push(4, 2);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['3|1|12|anime|bidirectional|1|1'], $this->links());
        self::assertSame(['1|1|mapping:3', '2|1|mapping:3'], $this->assignments());
        self::assertSame(['3|1'], $this->pushes());
    }

    public function testTheOlderLinkSurvivesEvenWhenItHasTheHigherId(): void
    {
        $this->connection(1, 'sonarr');
        $this->link(3, 'sonarr', 'inbound', 1, '12', '', 1, '2026-03-01 00:00:00');
        $this->link(4, 'sonarr', 'inbound', 1, '12', '', 2, '2026-01-01 00:00:00');

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['4|1|12||inbound|2|1'], $this->links());
    }

    public function testATypeWithOneConnectionTakesALinkNoCatalogHolds(): void
    {
        $this->connection(4, 'plex');
        $this->link(1, 'plex', 'inbound', null, 'Netflix', '', 1);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['1|4|Netflix|Netflix|inbound|1|1'], $this->links());
    }

    public function testAMediaServerKeyHeldAsAnIdBecomesTheLabelName(): void
    {
        $this->connection(4, 'plex');
        $this->connection(6, 'plex');
        $this->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name) VALUES
            (4, 'plex', '901', 'Netflix Originals')");
        $this->satellite('mediaserver_titles', 1, 4);
        $this->satellite('mediaserver_titles', 2, 6);
        $this->link(1, 'plex', 'inbound', null, '901', '', 1);
        $this->assignment(1, 1, 1);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['1|4|Netflix Originals|Netflix Originals|inbound|1|1'], $this->links());
        self::assertSame(['1|1|mapping:1'], $this->assignments());
    }

    public function testLabelKeysThatDifferOnlyByCaseAreOneLinkAndTheKeyComparesWithoutCase(): void
    {
        $this->connection(4, 'plex');
        $this->satellite('mediaserver_titles', 1, 4);
        $this->link(1, 'plex', 'inbound', 4, 'Netflix', '', 1, '2026-01-01 00:00:00');
        $this->link(2, 'plex', 'inbound', 4, 'netflix', '', 2, '2026-02-01 00:00:00');
        $this->assignment(1, 2, 2);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['1|4|Netflix|Netflix|inbound|1|1'], $this->links());
        self::assertSame(['1|1|mapping:1'], $this->assignments());
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM tag_mappings WHERE connection_id = 4 AND remote_key = 'NETFLIX'"));
        self::assertFalse($this->db->exec("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at) VALUES
            (4, 'Kids', 'skipped', '" . self::NOW . "'), (4, 'kids', 'skipped', '" . self::NOW . "')"));
    }

    public function testALinkNoConnectionCanTakeStopsTheStepAndChangesNothing(): void
    {
        $this->connection(4, 'plex');
        $this->connection(6, 'plex');
        $this->link(1, 'plex', 'inbound', null, 'Unknown', '', 1);

        $result = $this->apply();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('1 tag link(s) name no connection', $result->getMessage());
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('remote key "Unknown", tag 1', $this->warnings[0]);
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM pragma_table_info('tag_mappings') WHERE name = 'provider'"));
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM sqlite_master WHERE name = 'tag_groups'"));
        self::assertSame(1, $this->scalar('PRAGMA foreign_keys'));
    }

    public function testQueuedPushesStillReferenceTheRebuiltTable(): void
    {
        $this->connection(1, 'sonarr');
        $this->link(1, 'sonarr', 'outbound', 1, '5', '', 1);
        $this->push(1, 1);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['1|1'], $this->pushes());
        self::assertSame('tag_mappings', $this->db->querySingle("SELECT \"table\" FROM pragma_foreign_key_list('tag_pushes') WHERE \"from\" = 'mapping_id'"));
        self::assertFalse($this->db->exec("INSERT INTO tag_pushes (mapping_id, media_title_id, operation, available_at, created_at, updated_at)
            VALUES (99, 2, 'add', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')"));
    }

    public function testAnIdTheOldTableIssuedIsNeverIssuedAgain(): void
    {
        $this->connection(1, 'sonarr');
        $this->connection(2, 'sonarr');
        $this->exec("INSERT INTO mediamanager_tags (connection_id, service, remote_tag_id, name) VALUES
            (1, 'sonarr', '5', 'anime'), (2, 'sonarr', '5', 'kids')");
        $this->link(1, 'sonarr', 'inbound', null, '5', '', 1);
        $this->link(20, 'sonarr', 'inbound', 1, '6', '', 1);
        $this->exec('DELETE FROM tag_mappings WHERE id = 20');

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame(['1|1|5|anime|inbound|1|1', '21|2|5|kids|inbound|1|1'], $this->links());
    }

    public function testTheNewTablesAcceptTheirRowsAndRefuseUnknownValues(): void
    {
        $this->connection(1, 'sonarr');
        self::assertTrue($this->apply()->isSuccess());
        $now = self::NOW;

        $this->exec("INSERT INTO tag_groups (name, name_normalized, created_at, updated_at) VALUES ('Download control', 'download control', '{$now}', '{$now}')");
        $this->exec('UPDATE tags SET group_id = 1 WHERE id = 1');
        $this->exec("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at) VALUES (1, '5', 'unlinked', '{$now}')");
        $this->exec("INSERT INTO tag_sync_connections (connection_id, sync_kind, direction_kind, schedule_kind, interval_minutes,
                scope_kind, filters_json, clean_separators, title_case, keep_short_upper, random_colors, random_icons,
                link_same_names, remote_delete_kind, created_at, updated_at)
            VALUES (1, 'review', 'pull', 'with_app', 60, 'all', '[]', 0, 0, 1, 0, 0, 1, 'archive', '{$now}', '{$now}')");

        self::assertSame('[]', $this->db->querySingle('SELECT join_filters_json FROM tag_groups'));
        self::assertFalse($this->db->exec("UPDATE tag_sync_connections SET sync_kind = 'sometimes'"));
        self::assertFalse($this->db->exec("INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at) VALUES (1, '6', 'forgotten', '{$now}')"));
        self::assertFalse($this->db->exec('UPDATE tags SET group_id = 9 WHERE id = 2'));
        self::assertFalse($this->db->exec("INSERT INTO tag_mappings (connection_id, remote_key, direction, tag_id, created_at, updated_at)
            VALUES (1, '5', 'sideways', 1, '{$now}', '{$now}')"));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->connection(1, 'sonarr');
        $this->link(1, 'sonarr', 'inbound', null, '5', '', 1);
        self::assertTrue($this->apply()->isSuccess());
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $before = $this->links();

        self::assertTrue($this->apply()->isSuccess());
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));

        self::assertSame($before, $this->links());
    }

    private function connection(int $id, string $type): void
    {
        $this->exec(sprintf(
            "INSERT INTO connections (id, type, name, config_key) VALUES (%d, '%s', '%s %d', '%s_%d')",
            $id,
            $type,
            $type,
            $id,
            $type,
            $id,
        ));
    }

    /** Inserts a link in the v98 shape. */
    private function link(
        int $id,
        string $provider,
        string $direction,
        ?int $connectionId,
        string $remoteKey,
        string $remoteLabel,
        int $tagId,
        string $createdAt = self::NOW,
    ): void {
        $statement = $this->db->prepare(
            'INSERT INTO tag_mappings (id, provider, direction, connection_id, remote_key, remote_label, tag_id, enabled, created_at, updated_at)
             VALUES (:id, :provider, :direction, :connection_id, :remote_key, :remote_label, :tag_id, 1, :created_at, :created_at)',
        );
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':provider', $provider);
        $statement->bindValue(':direction', $direction);
        $statement->bindValue(':connection_id', $connectionId, $connectionId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $statement->bindValue(':remote_key', $remoteKey);
        $statement->bindValue(':remote_label', $remoteLabel);
        $statement->bindValue(':tag_id', $tagId, SQLITE3_INTEGER);
        $statement->bindValue(':created_at', $createdAt);
        self::assertNotFalse($statement->execute(), $this->db->lastErrorMsg());
        $statement->close();
    }

    private function assignment(int $mediaTitleId, int $tagId, int $mappingId): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
            VALUES ({$mediaTitleId}, {$tagId}, 'integration', 'mapping:{$mappingId}', '{$now}', '{$now}')");
    }

    private function satellite(string $table, int $mediaTitleId, int $connectionId): void
    {
        $now = self::NOW;
        $service = $table === 'mediaserver_titles' ? 'plex' : 'sonarr';
        $this->exec("INSERT INTO {$table} (media_title_id, connection_id, service, remote_id, created_at, updated_at)
            VALUES ({$mediaTitleId}, {$connectionId}, '{$service}', 'r{$mediaTitleId}', '{$now}', '{$now}')");
    }

    private function push(int $mappingId, int $mediaTitleId): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO tag_pushes (mapping_id, media_title_id, operation, available_at, created_at, updated_at)
            VALUES ({$mappingId}, {$mediaTitleId}, 'add', '{$now}', '{$now}', '{$now}')");
    }

    /** @return list<string> id|connection|key|name|direction|tag|enabled, in id order */
    private function links(): array
    {
        return $this->column("SELECT id || '|' || connection_id || '|' || remote_key || '|' || remote_name || '|' || direction
                || '|' || tag_id || '|' || enabled FROM tag_mappings ORDER BY id");
    }

    /** @return list<string> title|tag|source, in title order */
    private function assignments(): array
    {
        return $this->column("SELECT media_title_id || '|' || tag_id || '|' || source_key FROM media_title_tags
            WHERE source_kind = 'integration' ORDER BY media_title_id, source_key");
    }

    /** @return list<string> mapping|title */
    private function pushes(): array
    {
        return $this->column("SELECT mapping_id || '|' || media_title_id FROM tag_pushes ORDER BY mapping_id, media_title_id");
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $out = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $out[] = RowCast::string($row[0] ?? null);
        }
        $result->finalize();

        return $out;
    }

    private function scalar(string $sql): int
    {
        return RowCast::int($this->db->querySingle($sql));
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }

    /** @return Result<mixed> */
    private function apply(): Result
    {
        return $this->applyStep(new V99TitleTagSyncTables());
    }

    /** @return Result<mixed> */
    private function applyStep(MigrationStep $step): Result
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->warnings[] = $message;
        });

        return $step->apply($this->db, new SchemaDdlOperations($mainDatabase, $logger), $logger);
    }
}
