<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V133TaskKeys;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Models\LogLevel;
use App\Core\Utils\Cast;
use App\Tasks\User\Check\CheckSubtitleLanguages;
use App\Tasks\User\Check\CheckVideoTruncation;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\Tasks\TaskKeys;

/**
 * v132 to v133 on the schema of its day: the current schema with `task_key` named `task_id`
 * again, foreign keys on.
 *
 * Every id becomes its key in all seven tables, renamed and proposed ids reattach, a marker
 * under a renamed id yields to the current id's, the rows of removed tasks go and are
 * counted, the pinned tasks take keys, and a failure leaves version 132 as it was.
 */
final class V133TaskKeysTest extends TestCase
{
    /** @var list<string> */
    private const array TABLES = ['jobs', 'job_preset_snapshots', 'media_file_events', 'schedules', 'staged_outputs', 'task_presets', 'task_processed_files'];

    private MigrationFailureConnection $db;
    private SchemaDdlOperations $ddl;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->logger = new SpyLogger();
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($library, $this->logger);
        (new CurrentSchema($library, $this->ddl))->create();
        foreach (['schedule_task_presets', 'schedules', 'job_preset_snapshots', 'task_presets', 'staged_outputs', 'media_file_events', 'task_processed_files', 'jobs', 'app_settings'] as $table) {
            $this->exec('DELETE FROM ' . $table);
        }
        foreach (self::TABLES as $table) {
            $this->exec('ALTER TABLE ' . $table . ' RENAME COLUMN task_key TO task_id');
        }
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, '/tv/a.mkv', 'a.mkv', 'mkv', 1, 1, '2026-10-01 00:00:00'), (2, '/tv/b.mkv', 'b.mkv', 'mkv', 1, 1, '2026-10-01 00:00:00')");
        $this->exec('PRAGMA user_version = 132');
        $this->logger->entries = [];
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundredThirtyThree(): void
    {
        self::assertSame(133, (new V133TaskKeys())->targetVersion());
    }

    public function testEveryStoredIdBecomesItsKeyInEveryTable(): void
    {
        $this->exec("INSERT INTO jobs (id, task_id) VALUES (1, 'remux')");
        $this->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_id, options_json) VALUES (1, 0, 'Fast', 'remux', '{}')");
        $this->exec("INSERT INTO media_file_events (media_file_id, job_id, task_id, kind) VALUES (1, 1, 'remux', 'changed')");
        $this->exec("INSERT INTO task_processed_files (task_id, media_file_id, status) VALUES ('remux', 1, 'success')");
        $this->exec("INSERT INTO task_presets (id, preset_name, task_id) VALUES (1, 'Mine', 'clean-subtitle-files')");
        $this->exec("INSERT INTO schedules (id, schedule_name, task_id, next_due_at) VALUES (1, 'Nightly', 'system-library-scan', '2099-01-01 00:00:00')");
        $this->exec("INSERT INTO staged_outputs (job_id, task_id, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at)
            VALUES (1, 'split-multi-episode-file', 2, '/tv/b.mkv', 1, 1, '[]', '2026-10-01 00:00:00')");

        $this->apply();

        $remux = TaskKeys::of(Remux::class);
        self::assertSame([
            'jobs' => [$remux],
            'job_preset_snapshots' => [$remux],
            'media_file_events' => [$remux],
            'schedules' => [TaskKeys::scan('scan')],
            'staged_outputs' => [TaskKeys::of(SplitMultiEpisodeFile::class)],
            'task_presets' => [TaskKeys::of(CleanSubtitleFiles::class)],
            'task_processed_files' => [$remux],
        ], $this->taskKeysByTable());
        foreach (self::TABLES as $table) {
            self::assertFalse($this->ddl->columnExists($table, 'task_id'), $table);
        }
    }

    /** The 2026-10-01 renames and the Check tasks plan left ids that still name a live task. */
    #[DataProvider('reattachedIds')]
    public function testAnOlderIdReattachesToItsTask(string $id, string $taskClass): void
    {
        $this->exec("INSERT INTO jobs (id, task_id) VALUES (1, '" . $id . "')");

        $this->apply();

        self::assertSame([TaskKeys::of($taskClass)], $this->column('SELECT task_key FROM jobs'));
    }

    /** @return iterable<string, array{string, class-string}> */
    public static function reattachedIds(): iterable
    {
        yield 'renamed on 2026-10-01' => ['clean-subtitles', CleanSubtitleFiles::class];
        yield 'proposed by the Check plan' => ['check-video-truncation', CheckVideoTruncation::class];
        yield 'proposed by the Check plan, second' => ['check-subtitle-languages', CheckSubtitleLanguages::class];
    }

    /** A file processed under the old id and the current id keeps the current id's marker. */
    public function testAMarkerUnderARenamedIdYieldsToTheCurrentIdsMarker(): void
    {
        $this->exec("INSERT INTO task_processed_files (task_id, media_file_id, status) VALUES ('clean-subtitles', 1, 'old'), ('clean-subtitle-files', 1, 'current')");

        $this->apply();

        self::assertSame([TaskKeys::of(CleanSubtitleFiles::class) . ' current'], $this->column("SELECT task_key || ' ' || status FROM task_processed_files"));
    }

    /**
     * A removed task's rows go, children first: a schedule's link to its preset, its staged
     * output, then its job. Each table that lost rows says how many.
     */
    public function testTheRowsOfARemovedTaskAreDeletedAndCounted(): void
    {
        $this->exec("INSERT INTO jobs (id, task_id) VALUES (1, 'remux'), (2, 'retired-task'), (3, 'retired-task')");
        $this->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_id, options_json) VALUES (2, 0, 'Old', 'retired-task', '{}')");
        $this->exec("INSERT INTO media_file_events (media_file_id, job_id, task_id, kind) VALUES (1, 2, 'retired-task', 'changed')");
        $this->exec("INSERT INTO staged_outputs (job_id, task_id, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at)
            VALUES (3, 'retired-task', 2, '/tv/b.mkv', 1, 1, '[]', '2026-10-01 00:00:00')");
        $this->exec("INSERT INTO task_presets (id, preset_name, task_id) VALUES (1, 'Old', 'retired-task'), (2, 'Kept', 'remux')");
        $this->exec("INSERT INTO schedules (id, schedule_name, task_id, next_due_at) VALUES (1, 'Nightly', 'remux', '2099-01-01 00:00:00')");
        $this->exec('INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES (1, 0, 1), (1, 1, 2)');

        $this->apply();

        $remux = TaskKeys::of(Remux::class);
        self::assertSame([
            'jobs' => [$remux],
            'job_preset_snapshots' => [],
            'media_file_events' => [],
            'schedules' => [$remux],
            'staged_outputs' => [],
            'task_presets' => [$remux],
            'task_processed_files' => [],
        ], $this->taskKeysByTable());
        self::assertSame(['2'], $this->column('SELECT preset_id FROM schedule_task_presets'));
        self::assertSame([
            'schedule_task_presets lost 1 row(s) of removed tasks.',
            'staged_outputs lost 1 row(s) of removed tasks.',
            'task_presets lost 1 row(s) of removed tasks.',
            'job_preset_snapshots lost 1 row(s) of removed tasks.',
            'media_file_events lost 1 row(s) of removed tasks.',
            'jobs lost 2 row(s) of removed tasks.',
        ], $this->infoLines());
    }

    /** A staged output restricts the delete of its job, so a removed task's job it holds stays. */
    public function testAJobAStagedOutputStillHoldsIsKept(): void
    {
        $this->exec("INSERT INTO jobs (id, task_id) VALUES (1, 'retired-task')");
        $this->exec("INSERT INTO staged_outputs (job_id, task_id, media_file_id, source_path, source_size, source_mtime, outputs_json, staged_at)
            VALUES (1, 'split-multi-episode-file', 2, '/tv/b.mkv', 1, 1, '[]', '2026-10-01 00:00:00')");

        $this->apply();

        self::assertSame(['retired-task'], $this->column('SELECT task_key FROM jobs'));
    }

    public function testThePinnedTasksTakeKeysAndDropARemovedTask(): void
    {
        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES
            ('task_picker.pinned_tasks', '{\"order\":\"custom\",\"task_ids\":[\"remux\",\"retired-task\",\"clean-subtitles\",\"clean-subtitle-files\"]}')");

        $this->apply();

        self::assertSame(
            ['{"order":"custom","task_keys":["' . TaskKeys::of(Remux::class) . '","' . TaskKeys::of(CleanSubtitleFiles::class) . '"]}'],
            $this->column("SELECT setting_value FROM app_settings WHERE setting_key = 'task_picker.pinned_tasks'"),
        );
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->exec("INSERT INTO jobs (id, task_id) VALUES (1, 'remux'), (2, 'retired-task')");
        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('task_picker.pinned_tasks', '{\"order\":\"alphabetical\",\"task_ids\":[\"remux\"]}')");
        $this->apply();
        $once = MigrationDatabaseSnapshot::read($this->db);

        $this->apply();

        self::assertSame($once, MigrationDatabaseSnapshot::read($this->db));
    }

    /** A failed statement leaves every table, column and row at version 132. */
    #[DataProvider('failureStatements')]
    public function testAFailureLeavesTheDatabaseAtOneHundredThirtyTwo(string $operation, string $statement): void
    {
        $this->exec("INSERT INTO jobs (id, task_id) VALUES (1, 'remux'), (2, 'retired-task')");
        $this->exec("INSERT INTO task_processed_files (task_id, media_file_id, status) VALUES ('clean-subtitles', 1, 'old')");
        $before = MigrationDatabaseSnapshot::read($this->db);
        $this->db->failNext($operation, $statement);

        $result = (new V133TaskKeys())->apply($this->db, $this->ddl, $this->logger);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'rewrite' => ['prepare', 'UPDATE OR REPLACE "task_processed_files"'];
        yield 'key list' => ['prepare', 'INSERT OR IGNORE INTO temp.v133_task_keys'];
        yield 'delete' => ['exec', 'DELETE FROM "jobs"'];
        yield 'pinned tasks' => ['prepare', 'SELECT id, setting_value FROM app_settings'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    /** Every key is eight hex digits with a letter, and every older id maps to a key the step keeps. */
    public function testEveryKeyTheMapProducesIsAKeptKey(): void
    {
        $constants = (new \ReflectionClass(V133TaskKeys::class))->getConstants();
        $kept = array_values(is_array($constants['TASK_KEYS'] ?? null) ? $constants['TASK_KEYS'] : []);
        foreach ($kept as $key) {
            self::assertMatchesRegularExpression('/^(?=.*[a-f])[0-9a-f]{8}$/', Cast::toString($key));
        }
        foreach (['RENAMED_IDS', 'CHECK_PLAN_IDS'] as $name) {
            foreach (is_array($constants[$name] ?? null) ? $constants[$name] : [] as $id => $key) {
                self::assertContains($key, $kept, $name . ' maps ' . $id . ' to a key the step would delete.');
            }
        }
    }

    private function apply(): void
    {
        $result = (new V133TaskKeys())->apply($this->db, $this->ddl, $this->logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' | ' . $this->db->lastErrorMsg());
    }

    /** @return array<string, list<string>> */
    private function taskKeysByTable(): array
    {
        $keys = [];
        foreach (self::TABLES as $table) {
            $keys[$table] = $this->column('SELECT task_key FROM ' . $table . ' ORDER BY rowid');
        }

        return $keys;
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $rows = $this->db->query($sql);
        self::assertNotFalse($rows, $sql);
        $values = [];
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = Cast::toString($row[0]);
        }
        $rows->finalize();

        return $values;
    }

    /** @return list<string> */
    private function infoLines(): array
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            if ($entry['level'] === LogLevel::Info && is_string($entry['message'])) {
                $lines[] = $entry['message'];
            }
        }

        return $lines;
    }
}
