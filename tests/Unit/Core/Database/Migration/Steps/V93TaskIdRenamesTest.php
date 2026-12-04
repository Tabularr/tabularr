<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V93TaskIdRenames;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * Version 93 renames stored task ids and generated preset text.
 * Typed presets keep their text, and generated presets use the migration's frozen copy.
 */
final class V93TaskIdRenamesTest extends TestCase
{
    /** @var list<string> */
    private const array TABLES = ['jobs', 'job_preset_snapshots', 'media_file_events', 'schedules'];

    private MigrationFailureConnection $db;
    private SchemaDdlOperations $ddl;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        foreach (self::TABLES as $table) {
            $this->db->exec('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY, task_id TEXT)');
        }
        $this->db->exec(
            'CREATE TABLE task_presets (
                id INTEGER PRIMARY KEY,
                preset_name TEXT NOT NULL,
                task_id TEXT NOT NULL,
                description TEXT
            )',
        );
        $this->db->exec(
            'CREATE TABLE task_file_processed (
                task_id TEXT NOT NULL,
                media_file_id INTEGER NOT NULL,
                status TEXT NOT NULL,
                PRIMARY KEY (task_id, media_file_id)
            )',
        );
        $this->db->exec(
            'CREATE TABLE staged_outputs (
                id INTEGER PRIMARY KEY,
                task_id TEXT NOT NULL,
                media_file_id INTEGER NOT NULL,
                UNIQUE (task_id, media_file_id)
            )',
        );

        $this->logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($library, $this->logger);
    }

    /** Failed statements leave every schema object and row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_id) VALUES (1, 'subfixer')");
        $this->db->exec("INSERT INTO media_file_events (id, task_id) VALUES (1, 'fix-framecount')");
        $this->db->exec("INSERT INTO task_presets (id, preset_name, task_id, description) VALUES
            (1, 'Default - Find Sonarr Orphaned Files', 'find-sonarr-orphaned-files', 'Find media files that are no longer tracked by Sonarr.')");
        $this->db->exec('PRAGMA user_version = 92');
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V93TaskIdRenames())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        if ($statement !== 'BEGIN IMMEDIATE') {
            self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'prepare-1' => ['prepare', 'UPDATE "media_file_events"'];
        yield 'trigger-2' => ['trigger', 'CREATE TRIGGER reject_task BEFORE UPDATE ON media_file_events BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'prepare-3' => ['prepare', 'UPDATE task_presets SET description'];
        yield 'trigger-4' => ['trigger', 'CREATE TRIGGER reject_preset BEFORE UPDATE OF description ON task_presets BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testNullAndDuplicateTaskIdsAndCaseVariantsSurviveRepeatedRuns(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_id) VALUES (1, 'subfixer'), (2, 'subfixer'), (3, NULL), (4, 'Subfixer')");

        $first = (new V93TaskIdRenames())->apply($this->db, $this->ddl, $this->logger);
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $second = (new V93TaskIdRenames())->apply($this->db, $this->ddl, $this->logger);

        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));
        self::assertSame([true, true, ['fix-subtitles', 'fix-subtitles', null, 'Subfixer']], [
            $first->isSuccess(), $second->isSuccess(), $this->column('SELECT task_id FROM jobs ORDER BY id'),
        ]);
    }

    public function testAStagedOutputCollisionRollsBackEarlierTaskRenames(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_id) VALUES (1, 'subfixer')");
        $this->db->exec("INSERT INTO staged_outputs (id, task_id, media_file_id) VALUES (1, 'subfixer', 10), (2, 'fix-subtitles', 10)");
        $this->db->exec('PRAGMA user_version = 92');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = (new V93TaskIdRenames())->apply($this->db, $this->ddl, $this->logger);

        self::assertTrue($result->isFailure());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsNinetyThree(): void
    {
        self::assertSame(93, (new V93TaskIdRenames())->targetVersion());
    }

    public function testTheSourceIdsRemainRetired(): void
    {
        $registered = array_keys((new TaskRegistry())->all());

        foreach (V93TaskIdRenames::TASK_IDS as $old => $new) {
            // The v93 target may take a new name in a later catalog revision.
            self::assertNotContains($old, $registered, $old . ' is retired');
        }
    }

    public function testEveryStoredOldIdBecomesTheNewIdInEveryTable(): void
    {
        $id = 0;
        foreach (self::TABLES as $table) {
            foreach (array_keys(V93TaskIdRenames::TASK_IDS) as $old) {
                $this->db->exec('INSERT INTO ' . $table . " (id, task_id) VALUES (" . ++$id . ", '" . $old . "')");
            }
            $this->db->exec('INSERT INTO ' . $table . " (id, task_id) VALUES (" . ++$id . ", 'clean-subtitles')");
        }
        $this->db->exec("INSERT INTO media_file_events (id, task_id) VALUES (" . ++$id . ', NULL)');
        $this->db->exec("INSERT INTO task_presets (id, preset_name, task_id) VALUES (1, 'Mine', 'remove-non-english-subs')");
        $this->db->exec("INSERT INTO task_file_processed VALUES ('fix-framecount', 10, 'success')");
        $this->db->exec("INSERT INTO staged_outputs (id, task_id, media_file_id) VALUES (1, 'subfixer', 10)");

        $result = (new V93TaskIdRenames())->apply($this->db, $this->ddl, $this->logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $expected = [...array_values(V93TaskIdRenames::TASK_IDS), 'clean-subtitles'];
        foreach (['jobs', 'job_preset_snapshots', 'schedules'] as $table) {
            self::assertSame($expected, $this->column('SELECT task_id FROM ' . $table . ' ORDER BY id'), $table);
        }
        self::assertSame([...$expected, null], $this->column('SELECT task_id FROM media_file_events ORDER BY id'));
        self::assertSame(['remove-non-english-subtitles'], $this->column('SELECT task_id FROM task_presets'));
        self::assertSame(['fix-frame-count'], $this->column('SELECT task_id FROM task_file_processed'));
        self::assertSame(['fix-subtitles'], $this->column('SELECT task_id FROM staged_outputs'));
    }

    public function testAProcessedMarkerUnderBothIdsKeepsTheOldIdsRow(): void
    {
        $this->db->exec(
            "INSERT INTO task_file_processed VALUES ('fix-streamsize', 10, 'success'), ('fix-stream-size', 10, 'failed')",
        );

        $result = (new V93TaskIdRenames())->apply($this->db, $this->ddl, $this->logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            [['fix-stream-size', 'success']],
            $this->rows('SELECT task_id, status FROM task_file_processed'),
        );
    }

    public function testAGeneratedPresetTakesTheMigrationTextAndATypedOneKeepsItsOwn(): void
    {
        $this->db->exec(
            "INSERT INTO task_presets (id, preset_name, task_id, description) VALUES
                (1, 'Default - Find Sonarr Orphaned Files', 'find-sonarr-orphaned-files', 'Find media files that are no longer tracked by Sonarr.'),
                (2, 'My orphan sweep', 'find-sonarr-orphaned-files', 'Weekly.')",
        );

        $result = (new V93TaskIdRenames())->apply($this->db, $this->ddl, $this->logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            [
                ['Default - Find Untracked Episode Files', 'find-untracked-episode-files', 'Find episode files that Sonarr does not track.'],
                ['My orphan sweep', 'find-untracked-episode-files', 'Weekly.'],
            ],
            $this->rows('SELECT preset_name, task_id, description FROM task_presets ORDER BY id'),
        );
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE staged_outputs');
        $this->db->exec('DROP TABLE task_presets');
        $this->db->exec("INSERT INTO jobs (id, task_id) VALUES (1, 'subfixer')");

        $result = (new V93TaskIdRenames())->apply($this->db, $this->ddl, $this->logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['fix-subtitles'], $this->column('SELECT task_id FROM jobs'));
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): mixed => $row[0], $this->rows($sql));
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $rows = [];
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_values($row);
        }

        return $rows;
    }
}
