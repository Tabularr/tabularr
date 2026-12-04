<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskPresetBuiltInSync;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\TaskPresets\BuiltInPresetFixtureTask;
use Tests\Support\MigrationStates;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Unit\Tasks\BuiltInPresetContractTest;

/** Pins how the built-in rows follow the declarations, against the migrated schema. */
final class TaskPresetBuiltInSyncTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string TASK = 'f1c7e0a1';

    private SqliteConnection $db;

    private MainDatabase $library;

    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $directory = $this->createTemporaryDirectory('task-preset-built-ins');
        $this->logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($directory);
        $previous = getenv('TABULARR_DB_PATH');
        try {
            putenv('TABULARR_DB_PATH');
            $this->library = new MainDatabase(new SystemMonotonicClock(), $config, $this->logger);
        } finally {
            putenv($previous === false ? 'TABULARR_DB_PATH' : 'TABULARR_DB_PATH=' . $previous);
        }
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->library,
            $this->logger,
            new RuntimeDatabase($this->logger, $directory),
            new CacheSchema($this->logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
        $this->db = $this->library->getDb();
        $this->db->exec('DELETE FROM task_presets');
    }

    protected function tearDown(): void
    {
        $this->library->close();
    }

    /** @param list<TaskDefinition> $definitions */
    private function sync(array $definitions): TaskPresetBuiltInSync
    {
        $registry = self::createStub(TaskRegistry::class);
        $byKey = [];
        foreach ($definitions as $definition) {
            $byKey[$definition->getKey()] = $definition;
        }
        $registry->method('all')->willReturn($byKey);

        return new TaskPresetBuiltInSync($this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger), $registry);
    }

    /**
     * Syncs the built-ins these tasks declare and returns how many rows were written.
     *
     * @param list<TaskDefinition> $definitions
     */
    private function written(array $definitions): int
    {
        $written = $this->sync($definitions)->sync();
        self::assertTrue($written->isSuccess(), $written->getMessage());

        return $written->getValue();
    }

    /**
     * The fixture task with its built-ins replaced.
     *
     * @param list<array{key: string, name: string, description: string, options: array<string, mixed>}> $presets
     */
    private static function fixture(array $presets): TaskDefinition
    {
        $definition = BuiltInPresetContractTest::fixtureDefinition();

        return new TaskDefinition(self::TASK, $definition->getClassName(), $definition->getLabel(), '', true, false, 1, 'user', $definition->getOptionsSchema(), [], builtInPresets: $presets);
    }

    /** @return list<array{name: string, builtin_key: string|null, description: string, options_json: string}> */
    private function rows(): array
    {
        $rows = [];
        $result = $this->db->query('SELECT preset_name AS name, builtin_key, description, options_json FROM task_presets ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            /** @var array{name: string, builtin_key: string|null, description: string, options_json: string} $row */
            $rows[] = $row;
        }

        return $rows;
    }

    public function testMissingBuiltInsAreInsertedOnceAndAnUnchangedBootWritesNothing(): void
    {
        $sync = $this->sync([BuiltInPresetContractTest::fixtureDefinition()]);

        $first = $sync->sync();
        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertSame(2, $first->getValue());
        self::assertSame([
            ['name' => 'Fixture Standard', 'builtin_key' => 'f1c7e0a1:standard', 'description' => 'Repairs only, with every line as authored.', 'options_json' => '{"merge_lines":false,"line_length":42}'],
            ['name' => 'Fixture One Line', 'builtin_key' => 'f1c7e0a1:one-line', 'description' => 'Shapes each subtitle toward one wide line.', 'options_json' => '{"merge_lines":true,"shape":"wide","languages":["en"],"dry_run":true}'],
        ], $this->rows());
        self::assertSame(self::TASK, $this->db->querySingle("SELECT task_key FROM task_presets WHERE builtin_key = 'f1c7e0a1:standard'"));
        self::assertSame(2, $this->db->querySingle("SELECT COUNT(DISTINCT uid) FROM task_presets WHERE uid GLOB '" . str_repeat('[0-9a-f]', 32) . "'"));

        $again = $sync->sync();
        self::assertTrue($again->isSuccess());
        self::assertSame(0, $again->getValue());
    }

    public function testAChangedDeclarationRewritesTheRowAndKeepsItsId(): void
    {
        self::assertSame(2, $this->written([BuiltInPresetContractTest::fixtureDefinition()]));
        $id = $this->db->querySingle("SELECT id FROM task_presets WHERE builtin_key = 'f1c7e0a1:standard'");
        $uid = $this->db->querySingle("SELECT uid FROM task_presets WHERE builtin_key = 'f1c7e0a1:standard'");

        self::assertSame(1, $this->written([self::fixture([
            ['key' => 'standard', 'name' => 'Fixture Standard Renamed', 'description' => 'New words.', 'options' => ['line_length' => 50]],
            BuiltInPresetFixtureTask::BUILT_IN_PRESETS[1],
        ])]));
        self::assertSame($id, $this->db->querySingle("SELECT id FROM task_presets WHERE builtin_key = 'f1c7e0a1:standard'"));
        self::assertSame($uid, $this->db->querySingle("SELECT uid FROM task_presets WHERE builtin_key = 'f1c7e0a1:standard'"));
        self::assertSame(['name' => 'Fixture Standard Renamed', 'builtin_key' => 'f1c7e0a1:standard', 'description' => 'New words.', 'options_json' => '{"line_length":50}'], $this->rows()[0]);
    }

    public function testABuiltInThatLeavesTheCodeStaysAsAUserPresetWithItsSchedules(): void
    {
        self::assertSame(2, $this->written([BuiltInPresetContractTest::fixtureDefinition()]));
        $id = $this->db->querySingle("SELECT id FROM task_presets WHERE builtin_key = 'f1c7e0a1:standard'");

        self::assertSame(1, $this->written([self::fixture([BuiltInPresetFixtureTask::BUILT_IN_PRESETS[1]])]));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM task_presets'));
        self::assertNull($this->db->querySingle('SELECT builtin_key FROM task_presets WHERE id = ' . (int) $id));
        self::assertSame('Fixture Standard', $this->db->querySingle('SELECT preset_name FROM task_presets WHERE id = ' . (int) $id));
    }

    /** A user preset of the built-in's task takes a suffix, and one of another task keeps the name. */
    public function testAUserPresetOfTheBuiltInsTaskHoldingItsNameTakesTheFirstFreeSuffix(): void
    {
        $this->db->exec("INSERT INTO task_presets (preset_name, task_key, description, options_json) VALUES
            ('fixture standard', 'f1c7e0a1', '', '{}'),
            ('Fixture Standard (2)', 'f1c7e0a1', '', '{}'),
            ('Fixture Standard', 'c89a360c', '', '{}')");

        self::assertSame(2, $this->written([BuiltInPresetContractTest::fixtureDefinition()]));
        self::assertSame(
            ['fixture standard (3)', 'Fixture Standard (2)', 'Fixture Standard', 'Fixture Standard', 'Fixture One Line'],
            array_column($this->rows(), 'name'),
        );
    }

    public function testASecondBuiltInWithATakenNameInItsTaskIsLeftOut(): void
    {
        $other = new TaskDefinition('e2d4c6b8', self::class, 'Other Task', '', true, false, 1, 'user', [], [], builtInPresets: [
            ['key' => 'same', 'name' => 'FIXTURE STANDARD', 'description' => 'Another task.', 'options' => []],
        ]);
        $twice = self::fixture([...BuiltInPresetFixtureTask::BUILT_IN_PRESETS, ['key' => 'twice', 'name' => 'fixture one line', 'description' => 'Collides.', 'options' => []]]);

        self::assertSame(3, $this->written([$twice, $other]));
        self::assertSame(['f1c7e0a1:standard', 'f1c7e0a1:one-line', 'e2d4c6b8:same'], array_column($this->rows(), 'builtin_key'));
    }

    /**
     * Repairs Only and Timing Unchanged left the code, and Safe Text Normalization takes their
     * place. Every schedule and trigger that ran one of them runs it, a schedule that ran both
     * runs it once, and their rows go. Prefer One Line keeps its id under its new name, and a
     * user preset of the task holding a new name takes a suffix.
     */
    public function testRemovedFixBuiltInsHandTheirSchedulesAndTriggersToTheirSuccessor(): void
    {
        $definition = TaskRegistry::fromAttribute(FixEmbeddedSubtitles::class, (new TaskClassScanner())->getAttribute(FixEmbeddedSubtitles::class) ?? self::fail('Fix Embedded Subtitles has no task attribute.'));
        $task = $definition->getKey();
        $files = TaskKeys::of(FixSubtitleFiles::class);
        $this->db->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, builtin_key) VALUES
            (41, 'Standard Fix', '{$task}', '{}', '{$task}:standard'),
            (42, 'Repairs Only', '{$task}', '{}', '{$task}:repairs-only'),
            (43, 'Timing Unchanged', '{$task}', '{}', '{$task}:timing-unchanged'),
            (44, 'Prefer One Line', '{$task}', '{}', '{$task}:prefer-one-line'),
            (45, 'safe text normalization', '{$task}', '{}', NULL),
            (46, 'Repairs Only', '{$files}', '{}', NULL)");
        $this->db->exec("INSERT INTO schedules (id, schedule_name, task_key, next_due_at) VALUES
            (1, 'Nightly fix', '{$task}', '2030-01-01'),
            (2, 'Both', '{$task}', '2030-01-01')");
        $this->db->exec('INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES (1, 0, 42), (2, 0, 42), (2, 1, 43)');
        $this->db->exec("INSERT INTO triggers (id, name, source, task_key) VALUES (1, 'Sonarr fixes', 'sonarr', '{$task}'), (2, 'Radarr fixes', 'radarr', '{$task}')");
        $this->db->exec('INSERT INTO trigger_task_presets (trigger_id, position, preset_id) VALUES (1, 0, 43), (2, 0, 44)');

        self::assertSame(5, $this->written([$definition]));

        $names = [];
        $result = $this->db->query('SELECT id, preset_name FROM task_presets ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            /** @var array{id: int, preset_name: string} $row */
            $names[$row['id']] = $row['preset_name'];
        }
        $safe = $this->db->querySingle("SELECT id FROM task_presets WHERE builtin_key = '{$task}:safe-text'");
        self::assertIsInt($safe);
        self::assertSame([
            41 => 'Standard Fix',
            44 => 'Advanced One-Line Reshape',
            45 => 'safe text normalization (2)',
            46 => 'Repairs Only',
            $safe => 'Safe Text Normalization',
        ], $names);
        self::assertSame($safe, $this->db->querySingle('SELECT preset_id FROM schedule_task_presets WHERE schedule_id = 1'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM schedule_task_presets WHERE schedule_id = 2'));
        self::assertSame($safe, $this->db->querySingle('SELECT preset_id FROM schedule_task_presets WHERE schedule_id = 2'));
        self::assertSame($safe, $this->db->querySingle('SELECT preset_id FROM trigger_task_presets WHERE trigger_id = 1'));
        self::assertSame(44, $this->db->querySingle('SELECT preset_id FROM trigger_task_presets WHERE trigger_id = 2'));
        self::assertSame(0, $this->written([$definition]), 'A second boot writes nothing.');
    }

    public function testRepositoryListsBuiltInsFirstAndRefusesToChangeThem(): void
    {
        $this->db->exec("INSERT INTO task_presets (preset_name, task_key, description, options_json) VALUES ('Alpha', 'f1c7e0a1', '', '{}')");
        self::assertSame(2, $this->written([BuiltInPresetContractTest::fixtureDefinition()]));
        $repo = new TaskPresetRepository($this->library, new SqliteRunnerFactory(), $this->logger, new ResultHandler($this->logger), new TaskRegistry());

        $list = $repo->listAll();
        self::assertTrue($list->isSuccess());
        $listed = $list->getValue();
        self::assertSame(['Fixture One Line', 'Fixture Standard', 'Alpha'], array_map(static fn($preset): string => $preset->presetName, $listed));
        self::assertTrue($listed[0]->isBuiltIn());
        self::assertTrue($listed[0]->jsonSerialize()['is_built_in']);
        self::assertFalse($listed[2]->isBuiltIn());

        $id = $listed[0]->id;
        $update = $repo->updatePreset($id, ['preset_name' => 'Changed', 'task_key' => self::TASK, 'options' => []]);
        self::assertTrue($update->isInvalidArgumentFailure());
        self::assertSame(TaskPresetRepository::BUILT_IN_REFUSAL, $update->getMessage());
        $delete = $repo->deletePreset($id);
        self::assertTrue($delete->isInvalidArgumentFailure());
        self::assertSame(TaskPresetRepository::BUILT_IN_REFUSAL, $delete->getMessage());
        self::assertSame('Fixture One Line', $this->db->querySingle('SELECT preset_name FROM task_presets WHERE id = ' . $id));

        $skipped = [];
        $imported = $repo->importPresets([['preset_name' => 'fixture one line', 'task_key' => self::TASK, 'options' => ['merge_lines' => false]]], $skipped);
        self::assertTrue($imported->isSuccess());
        self::assertSame(0, $imported->getValue());
        self::assertSame(['A preset named "fixture one line" is built in here.'], $skipped);
        self::assertSame('{"merge_lines":true,"shape":"wide","languages":["en"],"dry_run":true}', $this->db->querySingle('SELECT options_json FROM task_presets WHERE id = ' . $id));
    }
}
