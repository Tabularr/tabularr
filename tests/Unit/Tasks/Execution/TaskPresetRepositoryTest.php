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
use App\Core\Models\LogLevel;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\User\Convert\EditTracks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins preset persistence and failures against the migrated schema. */
final class TaskPresetRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    private TaskPresetRepository $repo;

    private MainDatabase $library;

    protected function setUp(): void
    {
        $directory = $this->createTemporaryDirectory('task-presets');
        $this->logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($directory);
        $previous = getenv('TABULARR_DB_PATH');
        try {
            putenv('TABULARR_DB_PATH');
            $this->library = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $this->logger);
        } finally {
            putenv($previous === false ? 'TABULARR_DB_PATH' : 'TABULARR_DB_PATH=' . $previous);
        }
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->library,
            $this->logger,
            new RuntimeDatabase($this->logger, $directory),
            new CacheSchema($this->logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
        $this->db = $this->library->getDb();
        if ($this->name() !== 'testMigratedDatabaseContainsBuiltInPresets') {
            $this->db->exec('DELETE FROM task_presets');
            $this->db->exec("DELETE FROM sqlite_sequence WHERE name = 'task_presets'");
        }
        $this->repo = new TaskPresetRepository($this->library, new SqliteRunnerFactory(), $this->logger, resultHandler: new \App\Core\Utils\ResultHandler($this->logger), taskRegistry: new \App\Tasks\Execution\TaskRegistry());
    }

    protected function tearDown(): void
    {
        $this->db->setAuthorizer(null);
        $this->library->close();
    }

    public function testUnencodableOptionsReturnFailureWithoutWriting(): void
    {
        $result = $this->repo->createPreset('Rejected', 'scan', options: ['limit' => INF]);
        self::assertTrue($result->isFailure());
        self::assertSame(ResultSubtype::InvalidJsonFailure, $result->getSubtype());
        self::assertStringContainsString('options for storage', $result->getMessage());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_presets'));
    }

    public function testGetByIdReturnsPreset(): void
    {
        $this->db->exec("INSERT INTO task_presets (preset_name, task_key, description, options_json) VALUES ('Test Preset', 'scan', 'A test preset', '{}')");

        $result = $this->repo->getById(1);

        $this->assertTrue($result->isSuccess());
        $preset = $result->getValue();
        $this->assertSame('Test Preset', $preset->presetName);
        $this->assertSame('scan', $preset->taskKey);
    }

    /** Preset writes trim text and preserve unrelated presets. */
    public function testCreateAndUpdatePersistOnlyTheSelectedPreset(): void
    {
        $id = $this->repo->createPreset('  Nightly  ', '  scan  ', '  Old  ', ['path' => '/media/é'])->getValue();
        $other = $this->repo->createPreset('Other', 'scan')->getValue();
        $created = $this->db->querySingle('SELECT preset_name, task_key, description, options_json FROM task_presets WHERE id = ' . $id, true);
        $this->db->exec("UPDATE task_presets SET updated_at = '2000-01-01' WHERE id = " . $id);
        $result = $this->repo->updatePreset($id, [
            'preset_name' => '  Revised  ', 'task_key' => '  ' . TaskKeys::of(EditTracks::class) . '  ', 'description' => '  New  ', 'options' => ['gain' => 3],
        ]);
        $updated = $this->repo->getById($id)->getValue();
        self::assertSame([
            ['preset_name' => 'Nightly', 'task_key' => 'scan', 'description' => 'Old', 'options_json' => '{"path":"/media/é"}'],
            true, 'Revised', TaskKeys::of(EditTracks::class), 'New', ['gain' => 3], true, 'Other',
        ], [$created, $result->isSuccess(), $updated->presetName, $updated->taskKey, $updated->description,
            $updated->options, $updated->updatedAt !== '2000-01-01', $this->repo->getById($other)->getValue()->presetName]);
    }

    /** A new database holds no presets. The first web boot saves the starter ones. */
    public function testAMigratedDatabaseHoldsNoPresets(): void
    {
        self::assertSame([], $this->repo->listAll()->getValue());
    }

    /** A track preset of a settings bundle keeps the limits every preset has, and the rest import. */
    public function testImportLeavesOutATrackPresetAboveTheLimits(): void
    {
        $row = static fn(string $name, array $recipe): array => ['preset_name' => $name, 'task_key' => TaskKeys::of(EditTracks::class), 'options' => ['track_recipe' => $recipe]];
        $skipped = [];

        $imported = $this->repo->importPresets([
            $row(str_repeat('a', 101), ['version' => 2]),
            $row('Large', ['version' => 2, 'custom_rules' => [str_repeat('a', 512 * 1024)]]),
            $row('Fits', ['version' => 2]),
        ], $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(1, $imported->getValue());
        self::assertSame(['Fits'], array_map(static fn(TaskPreset $preset): string => $preset->presetName, $this->repo->listAll()->getValue()));
        self::assertCount(2, $skipped);
        self::assertStringContainsString('100 characters', $skipped[0]);
        self::assertStringContainsString('512 KB', $skipped[1]);
    }

    /** Every preset the repository writes gets its own portable id, and an edit keeps it. */
    public function testEveryInsertWritesADistinctPortableIdThatAnEditKeeps(): void
    {
        $id = $this->repo->createPreset('Nightly', 'scan')->getValue();
        self::assertTrue($this->repo->createPreset('Weekly', 'scan')->isSuccess());
        self::assertTrue($this->repo->importPresets([['preset_name' => 'Imported', 'task_key' => 'scan']])->isSuccess());
        $uid = $this->repo->getById($id)->getValue()->uid;

        self::assertTrue($this->repo->updatePreset($id, ['preset_name' => 'Nightly Renamed', 'task_key' => 'scan'])->isSuccess());

        self::assertSame(3, $this->db->querySingle("SELECT COUNT(DISTINCT uid) FROM task_presets WHERE uid GLOB '" . str_repeat('[0-9a-f]', 32) . "'"));
        self::assertSame($uid, $this->repo->getById($id)->getValue()->uid);
    }

    /** Replacing a preset clears omitted descriptions and invalid option containers. */
    public function testUpdateDefaultsNonArrayOptionsAndMissingDescription(): void
    {
        $id = $this->repo->createPreset('Old', 'scan', 'Old', ['gain' => 3])->getValue();
        $this->repo->updatePreset($id, ['preset_name' => 'New', 'task_key' => 'scan', 'options' => 'invalid'])->log(self::createStub(ResultHandler::class));
        $preset = $this->repo->getById($id)->getValue();
        self::assertSame(['', []], [$this->db->querySingle('SELECT description FROM task_presets WHERE id = ' . $id), $preset->options]);
    }

    /** Listing sorts names without case and selection preserves the caller order. */
    public function testListAndRequestedOrdering(): void
    {
        $zebra = $this->repo->createPreset('Zebra', 'scan')->getValue();
        $alpha = $this->repo->createPreset('alpha', 'scan')->getValue();
        $beta = $this->repo->createPreset('Beta', 'scan')->getValue();
        $listed = $this->repo->listAll()->getValue();
        $ordered = $this->repo->getByIdsOrdered([$zebra, $beta, $alpha], 'scan')->getValue();
        self::assertSame([['alpha', 'Beta', 'Zebra'], [$zebra, $beta, $alpha], [], [$beta]], [
            array_map(static fn(TaskPreset $preset): string => $preset->presetName, $listed),
            array_map(static fn(TaskPreset $preset): int => $preset->id, $ordered),
            $this->repo->getByIdsOrdered([])->getValue(),
            array_map(static fn(TaskPreset $preset): int => $preset->id, $this->repo->getByIdsOrdered([$beta])->getValue()),
        ]);
    }

    /** Invalid selections and incomplete writes return argument failures. */
    #[DataProvider('invalidOperations')]
    public function testInvalidArgumentsReturnFailures(string $operation): void
    {
        $first = $this->repo->createPreset('First', 'scan')->getValue();
        $second = $this->repo->createPreset('Second', TaskKeys::of(EditTracks::class))->getValue();
        $result = match ($operation) {
            'create name' => $this->repo->createPreset('  ', 'scan'),
            'create task' => $this->repo->createPreset('Name', '  '),
            'update id' => $this->repo->updatePreset(0, ['preset_name' => 'Name', 'task_key' => 'scan']),
            'update name' => $this->repo->updatePreset($first, ['task_key' => 'scan']),
            'update task' => $this->repo->updatePreset($first, ['preset_name' => 'Name']),
            'duplicate' => $this->repo->getByIdsOrdered([$first, $first]),
            'mixed tasks' => $this->repo->getByIdsOrdered([$first, $second]),
            default => $this->repo->getByIdsOrdered([$first], TaskKeys::of(EditTracks::class)),
        };
        self::assertTrue($result->isInvalidArgumentFailure());
    }

    /** @return array<string, array{string}> */
    public static function invalidOperations(): array
    {
        $names = ['create name', 'create task', 'update id', 'update name', 'update task', 'duplicate', 'mixed tasks', 'wrong task'];
        return array_combine($names, array_map(static fn(string $name): array => [$name], $names));
    }

    /** An ordered selection fails when any requested preset is absent. */
    public function testOrderedLookupReportsMissingIds(): void
    {
        $id = $this->repo->createPreset('Exists', 'scan')->getValue();
        self::assertTrue($this->repo->getByIdsOrdered([$id, $id + 1])->isFileNotFoundFailure());
    }

    /** Import updates a matching name without case and reads options from the supplied config. */
    public function testImportMatchesNamesWithoutCaseAndAcceptsConfig(): void
    {
        $id = $this->repo->createPreset('Nightly', 'scan')->getValue();
        $result = $this->repo->importPresets([
            ['preset_name' => ' nightly ', 'task_key' => ' scan ', 'description' => 'Updated', 'config' => ['gain' => 4]],
            ['preset_name' => 'New', 'task_key' => 'scan', 'config' => 'invalid'],
        ]);
        if ($result->isFailure()) {
            self::fail($result->getMessage());
        }
        $preset = $this->repo->getById($id)->getValue();
        self::assertSame([2, 2, 'Nightly', 'scan', 'Updated', ['gain' => 4], []], [
            $result->getValue(), $this->db->querySingle('SELECT COUNT(*) FROM task_presets'),
            $preset->presetName, $preset->taskKey, $preset->description, $preset->options,
            $this->repo->getById($id + 1)->getValue()->options,
        ]);
    }

    /** Read failures and rejected writes remain database failures at the repository boundary. */
    #[DataProvider('failureOperations')]
    public function testDatabaseFailures(string $operation, string $failure): void
    {
        $id = $this->repo->createPreset('Default - Scan', 'scan', 'Original')->getValue();
        if ($failure === 'table') {
            $this->db->exec('DROP TABLE ' . ($operation === 'schedule' ? 'schedule_task_presets' : 'task_presets'));
        } elseif ($failure === 'prepare') {
            $action = match ($operation) {
                'create', 'import insert' => 18,
                'update', 'import update' => 23,
                default => 9,
            };
            $this->db->setAuthorizer(static fn(int $code, ?string $table): int => $code === $action && $table === 'task_presets' ? \Pdo\Sqlite::DENY : \Pdo\Sqlite::OK);
        } else {
            $action = match ($operation) {
                'create', 'import insert' => 'INSERT',
                'update', 'import update' => 'UPDATE',
                default => 'DELETE',
            };
            $this->db->exec('CREATE TRIGGER reject_write BEFORE ' . $action . " ON task_presets BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        }
        $result = match ($operation) {
            'get' => $this->repo->getById($id),
            'ordered' => $this->repo->getByIdsOrdered([$id]),
            'list' => $this->repo->listAll(),
            'create' => $this->repo->createPreset('New', 'scan'),
            'update' => $this->repo->updatePreset($id, ['preset_name' => 'New', 'task_key' => 'scan']),
            'delete', 'schedule' => $this->repo->deletePreset($id),
            'import insert' => $this->repo->importPresets([['preset_name' => 'New', 'task_key' => 'scan']]),
            default => $this->repo->importPresets([['preset_name' => 'Default - Scan', 'task_key' => 'scan']]),
        };
        self::assertTrue($result->isDatabaseFailure());
    }

    /** @return array<string, array{string, string}> */
    public static function failureOperations(): array
    {
        $cases = [];
        foreach (['get', 'ordered', 'list', 'delete', 'schedule', 'import insert'] as $operation) {
            $cases[$operation . ' table'] = [$operation, 'table'];
        }
        foreach (['create', 'update', 'delete', 'import insert', 'import update'] as $operation) {
            foreach (['prepare', 'execute'] as $failure) {
                $cases[$operation . ' ' . $failure] = [$operation, $failure];
            }
        }
        return $cases;
    }

    public function testGetByIdReturnsNotFound(): void
    {
        $result = $this->repo->getById(999);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isFileNotFoundFailure());
    }

    /**
     * The whole delete path against a real connection, statement runner and all.
     *
     * Every prepared statement here is prepared for real, which is the point:
     * the schedule-reference check used to hand fetchOne() SQL that already
     * ended in `LIMIT 1`, fetchOne() appended its own, and the resulting
     * `LIMIT 1 LIMIT 1` failed to prepare. So this method returned a failure
     * and returned it *before* reaching the DELETE. Nothing was ever deleted,
     * and no test that stubbed the runner could have noticed.
     */
    public function testDeletePresetRemovesTheRow(): void
    {
        $createResult = $this->repo->createPreset('Doomed', TaskKeys::of(EditTracks::class), 'To be deleted');
        $this->assertTrue($createResult->isSuccess());
        $presetId = $createResult->getValue();

        $result = $this->repo->deletePreset($presetId);

        $this->assertTrue($result->isSuccess(), 'deletePreset() reported: ' . $result->getMessage());
        $this->assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_presets WHERE id = ' . $presetId));
        $this->assertTrue($this->repo->getById($presetId)->isFileNotFoundFailure());
    }

    public function testDeletePresetRefusesAPresetAScheduleStillReferences(): void
    {
        $presetId = $this->repo->createPreset('Nightly tracks', TaskKeys::of(EditTracks::class))->getValue();
        $this->db->exec("INSERT INTO schedules (id, schedule_name, task_key, next_due_at) VALUES (5, 'Nightly sweep', '" . TaskKeys::of(EditTracks::class) . "', '2030-01-01')");
        $this->db->exec("INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES (5, 0, {$presetId})");

        $result = $this->repo->deletePreset($presetId);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isInvalidArgumentFailure());
        // The refusal has to name the schedule, or it is not actionable.
        $this->assertStringContainsString('Nightly sweep', $result->getMessage());
        $this->assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM task_presets WHERE id = ' . $presetId));
    }

    public function testDeletePresetIgnoresAReferenceToADifferentPreset(): void
    {
        // The reference check is per-preset: a schedule pointing at some other
        // preset must not block this one. A `LIMIT 1` in the wrong place (or a
        // dropped WHERE) would make every delete look referenced.
        $keptId = $this->repo->createPreset('Referenced', TaskKeys::of(EditTracks::class))->getValue();
        $doomedId = $this->repo->createPreset('Unreferenced', TaskKeys::of(EditTracks::class))->getValue();
        $this->db->exec("INSERT INTO schedules (id, schedule_name, task_key, next_due_at) VALUES (5, 'Nightly sweep', '" . TaskKeys::of(EditTracks::class) . "', '2030-01-01')");
        $this->db->exec("INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES (5, 0, {$keptId})");

        $this->assertTrue($this->repo->deletePreset($doomedId)->isSuccess());
        $this->assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_presets WHERE id = ' . $doomedId));
        $this->assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM task_presets WHERE id = ' . $keptId));
    }

    public function testDeletePresetNamesEveryScheduleAndTriggerInOneRefusal(): void
    {
        $taskKey = TaskKeys::of(EditTracks::class);
        $presetId = $this->repo->createPreset('Nightly tracks', $taskKey)->getValue();
        $this->bindSchedule(5, 'Weekly sweep', $presetId);
        $this->bindSchedule(6, 'nightly sweep', $presetId);
        $this->bindTrigger(7, 'Sonarr imports', $presetId);

        $result = $this->repo->deletePreset($presetId);

        $this->assertTrue($result->isInvalidArgumentFailure());
        $this->assertSame(
            '"Nightly tracks" is used by the schedules "nightly sweep" and "Weekly sweep" and the trigger "Sonarr imports".'
            . ' Choose another preset in them first.',
            $result->getMessage(),
        );
        $this->assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM task_presets WHERE id = ' . $presetId));
    }

    public function testASinglePresetUserIsNamedAsIt(): void
    {
        $presetId = $this->repo->createPreset('Nightly tracks', TaskKeys::of(EditTracks::class))->getValue();
        $this->bindTrigger(7, 'Sonarr imports', $presetId);

        $this->assertSame(
            '"Nightly tracks" is used by the trigger "Sonarr imports". Choose another preset in it first.',
            $this->repo->deletePreset($presetId)->getMessage(),
        );
    }

    public function testTwoSchedulesSharingANameAreBothNamed(): void
    {
        // Schedule names may repeat, and the refusal must say that two need changing.
        $presetId = $this->repo->createPreset('Nightly tracks', TaskKeys::of(EditTracks::class))->getValue();
        $this->bindSchedule(5, 'Nightly sweep', $presetId);
        $this->bindSchedule(6, 'Nightly sweep', $presetId);

        $this->assertSame(['Nightly sweep', 'Nightly sweep'], $this->repo->usageOf($presetId)->getValue()->schedules);
        $this->assertSame(
            '"Nightly tracks" is used by the schedules "Nightly sweep" and "Nightly sweep". Choose another preset in them first.',
            $this->repo->deletePreset($presetId)->getMessage(),
        );
    }

    public function testRefusalsTheDialogShowsLogAtNotice(): void
    {
        // A warning line becomes an Events row, and the dialog already shows the refusal.
        $taskKey = TaskKeys::of(EditTracks::class);
        $presetId = $this->repo->createPreset('Nightly tracks', $taskKey)->getValue();
        $this->bindTrigger(7, 'Sonarr imports', $presetId);

        $this->assertSame(LogLevel::Notice, $this->repo->deletePreset($presetId)->getLogLevel());
        $this->assertSame(LogLevel::Notice, $this->repo->createPreset('NIGHTLY TRACKS', $taskKey)->getLogLevel());
        $this->assertSame(LogLevel::Notice, $this->repo->deletePreset(999)->getLogLevel());
    }

    public function testUsageByPresetGroupsSchedulesAndTriggersPerPreset(): void
    {
        $taskKey = TaskKeys::of(EditTracks::class);
        $first = $this->repo->createPreset('First', $taskKey)->getValue();
        $second = $this->repo->createPreset('Second', $taskKey)->getValue();
        $unused = $this->repo->createPreset('Unused', $taskKey)->getValue();
        $this->bindSchedule(5, 'Nightly sweep', $first);
        $this->bindTrigger(7, 'Sonarr imports', $first);
        $this->bindTrigger(8, 'Radarr imports', $second);

        $usage = $this->repo->usageByPreset();

        $this->assertTrue($usage->isSuccess(), $usage->getMessage());
        $byPreset = $usage->getValue();
        $this->assertSame([$first, $second], array_keys($byPreset));
        $this->assertSame([['Nightly sweep'], ['Sonarr imports']], [$byPreset[$first]->schedules, $byPreset[$first]->triggers]);
        $this->assertSame([[], ['Radarr imports']], [$byPreset[$second]->schedules, $byPreset[$second]->triggers]);
        $this->assertFalse($this->repo->usageOf($unused)->getValue()->isInUse());
        $this->assertSame(['Radarr imports'], $this->repo->usageOf($second)->getValue()->triggers);
    }

    public function testCopyNameTakesTheFirstFreeNameOfItsTaskIgnoringCase(): void
    {
        $taskKey = TaskKeys::of(EditTracks::class);
        $this->assertTrue($this->repo->createPreset('Nightly (Copy)', 'scan')->isSuccess());
        $this->assertSame('Nightly (Copy)', $this->repo->copyName('Nightly', $taskKey)->getValue());

        $this->assertTrue($this->repo->createPreset('nightly (copy)', $taskKey)->isSuccess());
        $this->assertTrue($this->repo->createPreset('Nightly (Copy 2)', $taskKey)->isSuccess());

        $this->assertSame('Nightly (Copy 3)', $this->repo->copyName('Nightly', $taskKey)->getValue());
        $this->assertSame('NIGHTLY (COPY) (2)', $this->repo->freeName('NIGHTLY (COPY)', 'scan')->getValue());
        $this->assertSame('Nightly (Copy)', $this->repo->freeName('Nightly (Copy)', 'other')->getValue());
    }

    private function bindSchedule(int $scheduleId, string $name, int $presetId): void
    {
        $this->db->exec("INSERT INTO schedules (id, schedule_name, task_key, next_due_at) VALUES ({$scheduleId}, '{$name}', '" . TaskKeys::of(EditTracks::class) . "', '2030-01-01')");
        $this->db->exec("INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES ({$scheduleId}, 0, {$presetId})");
    }

    private function bindTrigger(int $triggerId, string $name, int $presetId): void
    {
        $this->db->exec("INSERT INTO triggers (id, name, source, task_key) VALUES ({$triggerId}, '{$name}', 'sonarr', '" . TaskKeys::of(EditTracks::class) . "')");
        $this->db->exec("INSERT INTO trigger_task_presets (trigger_id, position, preset_id) VALUES ({$triggerId}, 0, {$presetId})");
    }

    public function testDeletePresetReportsAnUnknownPreset(): void
    {
        $result = $this->repo->deletePreset(999);

        $this->assertTrue($result->isFileNotFoundFailure());
    }

    public function testANameTakenInTheSameTaskIsRefusedOnCreateAndRenameIgnoringCase(): void
    {
        $tracks = TaskKeys::of(EditTracks::class);
        $owner = $this->repo->createPreset('Nightly', $tracks)->getValue();
        $other = $this->repo->createPreset('Other', $tracks, 'Keep', ['deep' => true])->getValue();
        $created = $this->repo->createPreset('NIGHTLY', $tracks)->log(new ResultHandler($this->logger));
        $renamed = $this->repo->updatePreset($other, ['preset_name' => 'nightly', 'task_key' => $tracks])->log(new ResultHandler($this->logger));
        self::assertTrue($created->isInvalidArgumentFailure());
        self::assertTrue($renamed->isInvalidArgumentFailure());
        foreach ([$created, $renamed] as $refused) {
            $refused->log(new ResultHandler($this->logger));
            self::assertTrue($refused->isInvalidArgumentFailure());
            self::assertStringContainsString('already exists for Edit Tracks.', $refused->getMessage());
        }
        self::assertSame('Other', $this->repo->getById($other)->getValue()->presetName);
        self::assertSame('Nightly', $this->repo->getById($owner)->getValue()->presetName);
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM task_presets'));
    }

    /** Two tasks may each hold one name, and a rename into another task's name is allowed. */
    public function testTwoTasksHoldOneName(): void
    {
        $tracks = $this->repo->createPreset('Nightly', TaskKeys::of(EditTracks::class))->getValue();
        $scan = $this->repo->createPreset('NIGHTLY', 'scan')->log(new ResultHandler($this->logger));
        $other = $this->repo->createPreset('Other', 'scan')->getValue();
        $renamed = $this->repo->updatePreset($other, ['preset_name' => 'nightly', 'task_key' => 'scan'])->log(new ResultHandler($this->logger));

        self::assertTrue($scan->isSuccess(), $scan->getMessage());
        self::assertTrue($renamed->isInvalidArgumentFailure(), 'The name is taken in its own task.');
        self::assertStringContainsString('already exists for an unavailable task.', $renamed->getMessage());
        self::assertSame('Nightly', $this->repo->getById($tracks)->getValue()->presetName);
        self::assertSame(3, $this->db->querySingle('SELECT COUNT(*) FROM task_presets'));
    }

    public function testRenameKeepsTheIdAndAllowsChangingItsOwnCase(): void
    {
        $id = $this->repo->createPreset('Nightly', 'scan', 'Keep', ['deep' => true])->getValue();
        $result = $this->repo->updatePreset($id, [
            'preset_name' => 'NIGHTLY', 'task_key' => 'scan', 'description' => 'Keep', 'options' => ['deep' => true],
        ])->log(new ResultHandler($this->logger));
        self::assertTrue($result->isSuccess());
        $preset = $this->repo->getById($id)->getValue();
        self::assertSame([$id, 'NIGHTLY', 'Keep', ['deep' => true]], [$preset->id, $preset->presetName, $preset->description, $preset->options]);
    }

    public function testImportMatchesANameOnlyWithinItsTask(): void
    {
        $id = $this->repo->createPreset('Nightly', TaskKeys::of(EditTracks::class), 'Keep', ['deep' => true])->getValue();
        $skipped = [];
        $result = $this->repo->importPresets([
            ['preset_name' => 'NIGHTLY', 'task_key' => 'scan', 'options' => ['deep' => false]],
            ['preset_name' => 'Fresh', 'task_key' => 'scan'],
            ['preset_name' => 'fresh', 'task_key' => TaskKeys::of(EditTracks::class)],
        ], $skipped)->log(new ResultHandler($this->logger));
        self::assertTrue($result->isSuccess());
        self::assertSame(3, $result->getValue());
        self::assertSame([], $skipped);
        self::assertSame(4, $this->db->querySingle('SELECT COUNT(*) FROM task_presets'));
        $preset = $this->repo->getById($id)->getValue();
        self::assertSame(['Nightly', 'Keep', ['deep' => true]], [$preset->presetName, $preset->description, $preset->options]);
    }

    public function testImportInsertsANewPreset(): void
    {
        $result = $this->repo->importPresets([
            ['preset_name' => 'Nightly subs', 'task_key' => 'subtitle-fixer', 'options' => ['aggressive' => true]],
        ]);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame(1, $result->getValue());
        $this->assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM task_presets WHERE preset_name = 'Nightly subs'"));
        $this->assertSame(
            '{"aggressive":true}',
            $this->db->querySingle("SELECT options_json FROM task_presets WHERE preset_name = 'Nightly subs'"),
        );
    }

    public function testImportUpdatesAPresetOfTheSameNameInsteadOfDuplicatingIt(): void
    {
        $seeded = $this->repo->createPreset('Nightly subs', 'subtitle-fixer', 'old', ['aggressive' => false]);
        $this->assertTrue($seeded->isSuccess(), 'Fixture setup failed: ' . $seeded->getMessage());

        $result = $this->repo->importPresets([
            ['preset_name' => 'Nightly subs', 'task_key' => 'subtitle-fixer', 'description' => 'new', 'options' => ['aggressive' => true]],
        ]);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM task_presets'));
        $this->assertSame('new', $this->db->querySingle("SELECT description FROM task_presets WHERE preset_name = 'Nightly subs'"));
        $this->assertSame('{"aggressive":true}', $this->db->querySingle("SELECT options_json FROM task_presets WHERE preset_name = 'Nightly subs'"));
    }

    public function testImportSkipsRowsWithoutANameOrTask(): void
    {
        $result = $this->repo->importPresets([
            ['preset_name' => '', 'task_key' => 'subtitle-fixer'],
            ['preset_name' => 'No task', 'task_key' => ''],
            ['preset_name' => 'Good', 'task_key' => 'subtitle-fixer'],
        ]);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $this->assertSame(1, $result->getValue());
        $this->assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM task_presets'));
    }
}
