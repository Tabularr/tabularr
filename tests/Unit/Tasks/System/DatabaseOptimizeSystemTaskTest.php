<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Database\DatabaseCompaction;
use App\Core\Database\DatabaseDamageHealthCheck;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\MainDatabase;
use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\SearchIndexCompactor;
use App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache;
use App\MetadataProvider\Repositories\MetadataProviderLookupSweep;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\DatabaseOptimizeSystemTask;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\DatabaseFileFixtures;
use Tests\Support\Logging\FaultRunningLogger;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Regression coverage for the "Optimize Databases" system task: it must reach
 * every SQLite database the app maintains, including the ATTACHed runtime.db schema
 * that a bare VACUUM on the main connection never touches (see
 * docs/CODING_STANDARDS.md and MkvMergeMetadataCache). The cache tables
 * (cache_versions, cache_folder_counts) now live in the main library database, so
 * the main VACUUM already covers them. There is no separate cache database to
 * vacuum. Also locks in that a failure anywhere is surfaced (never silently
 * swallowed).
 */
#[AllowMockObjectsWithoutExpectations]
final class DatabaseOptimizeSystemTaskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The line that stands while the databases are compacted, which says what waits meanwhile. */
    private const string INDEXES_DONE = 'Compacted search indexes. The databases are next, and other tasks, schedules, and calls of other apps wait until they are compacted.';

    /** @var \PHPUnit\Framework\MockObject\MockObject&MkvMergeMetadataCache */
    private MkvMergeMetadataCache $mkvMergeCache;
    /** @var \PHPUnit\Framework\MockObject\MockObject&TaskRunHistory */
    private TaskRunHistory $taskRunHistory;
    /** @var \PHPUnit\Framework\MockObject\MockObject&MainDatabase */
    private MainDatabase $mainDatabase;
    /** @var \PHPUnit\Framework\MockObject\MockObject&RuntimeDatabase */
    private RuntimeDatabase $taskDatabase;
    /** @var Stub&SearchIndexCompactor */
    private SearchIndexCompactor $searchIndexCompactor;
    private PlannerStatisticsRefresher $plannerStatisticsRefresher;
    private MetadataProviderLookupSweep $providerLookupSweep;
    private SqliteConnection $mainConnection;
    private string $runtimeDir;
    private DatabaseCompaction $compaction;

    public function testEveryStepReportsItsProgressAndTheClosingDatabaseCount(): void
    {
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });
        $result = $this->createTask()->execute($this->createContext(), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertSame([
            ['running', 2, 'Checking database integrity.'],
            ['running', 5, NameMark::fromStars('Starting *Optimize Databases* (prune + vacuum).')],
            ['running', 12, 'Optimized mkvmerge metadata cache.'],
            ['running', 25, 'Optimized Task run history.'],
            ['running', 38, 'Deleted unlinked provider lookup rows.'],
            ['running', 51, self::INDEXES_DONE],
            ['running', 64, 'Vacuumed Main library database.'],
            ['running', 77, 'Vacuumed Runtime database (runtime.db).'],
            ['running', 90, 'Refreshed query planner statistics.'],
        ], $events);
        $outcome = $result->getValue();
        self::assertInstanceOf(\App\Tasks\Execution\Models\SystemTaskOutcome::class, $outcome);
        self::assertSame('The main database had nothing to give back to the disk. The runtime database had nothing to give back to the disk. ' . NameMark::fromStars('*Optimize Databases* also deleted old cached rows, made the search indexes smaller, and refreshed the statistics that keep lists fast. 2 databases compacted.'), $outcome->terminalMessage());
    }

    /**
     * Each line that starts a step of long work is written at once, because the step calls nothing
     * until it ends, and a line written within the cadence of the one before would wait until then.
     * The integrity line is the run's first, which the worker writes at once already, and the
     * statistics line ends the run.
     */
    public function testEachLineBeforeALongStepIsWrittenAtOnce(): void
    {
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = $message;
        });
        $reporter->method('writeNextLine')->willReturnCallback(static function () use (&$events): void {
            $events[] = 'write the next line at once';
        });

        self::assertTrue($this->createTask()->execute($this->createContext(), $reporter)->isSuccess());

        self::assertSame([
            'Checking database integrity.',
            'write the next line at once',
            NameMark::fromStars('Starting *Optimize Databases* (prune + vacuum).'),
            'write the next line at once',
            'Optimized mkvmerge metadata cache.',
            'write the next line at once',
            'Optimized Task run history.',
            'write the next line at once',
            'Deleted unlinked provider lookup rows.',
            'write the next line at once',
            self::INDEXES_DONE,
            'write the next line at once',
            'Vacuumed Main library database.',
            'write the next line at once',
            'Vacuumed Runtime database (runtime.db).',
            'Refreshed query planner statistics.',
        ], $events);
    }

    public function testAFailedLookupSweepIsNamedAndTheVacuumsStillRun(): void
    {
        $sweep = $this->createMock(MetadataProviderLookupSweep::class);
        $sweep->expects(self::once())->method('run')->willReturn(Result::databaseFailure('The sweep was refused.'));
        $this->providerLookupSweep = $sweep;
        $this->mainDatabase->expects(self::once())->method('vacuum')->willReturn(Result::success());

        $result = $this->createTask()->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame(NameMark::fromStars('*Optimize Databases* completed with failures: Provider lookup rows.'), $result->getMessage());
    }

    public function testAFailedStepDoesNotStrandTheLaterStepsOrHideTheTerminalFailure(): void
    {
        $this->mkvMergeCache = $this->createMock(MkvMergeMetadataCache::class);
        $this->mkvMergeCache->method('optimize')->willReturn(Result::databaseFailure('Prune refused.'));
        $refresher = $this->createMock(PlannerStatisticsRefresher::class);
        $refresher->expects(self::once())->method('run')->willReturn(Result::successWithInt(1));
        $this->plannerStatisticsRefresher = $refresher;
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message, ?string $file, string $level) use (&$events): void {
            $events[] = [$status, $percent, $message, $file, $level];
        });
        $result = $this->createTask()->execute($this->createContext(), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        $message = NameMark::fromStars('*Optimize Databases* completed with failures: mkvmerge metadata cache.');

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame($message, $result->getMessage());
        self::assertSame(['failed', 100, $message, null, 'error'], end($events));
    }

    protected function setUp(): void
    {
        $this->mkvMergeCache = $this->createMock(MkvMergeMetadataCache::class);
        $this->taskRunHistory = $this->createMock(TaskRunHistory::class);
        $this->mainDatabase = $this->createMock(MainDatabase::class);
        $this->taskDatabase = $this->createMock(RuntimeDatabase::class);
        $this->searchIndexCompactor = self::createStub(SearchIndexCompactor::class);
        $this->searchIndexCompactor->method('compact')->willReturn(Result::successWithInt(3));
        $this->plannerStatisticsRefresher = self::createStub(PlannerStatisticsRefresher::class);
        $this->plannerStatisticsRefresher->method('run')->willReturn(Result::successWithInt(171));
        $this->providerLookupSweep = self::createStub(MetadataProviderLookupSweep::class);
        $this->providerLookupSweep->method('run')->willReturn(Result::successWithInt(4));

        // All two "optimize" steps default to success; individual tests override.
        $this->mkvMergeCache->method('optimize')->willReturn(Result::success());
        $this->taskRunHistory->method('optimize')->willReturn(Result::success());

        // Real files, because the integrity check opens each file by its path and runs
        // quick_check on it.
        $this->runtimeDir = $this->createTemporaryDirectory('optimize-task');
        $this->compaction = new DatabaseCompaction($this->runtimeDir . '/database-compaction.lock');
        $mainPath = DatabaseFileFixtures::usable($this->runtimeDir . '/tabularr.db');
        $runtimePath = DatabaseFileFixtures::usable($this->runtimeDir . '/runtime.db');
        $this->mainConnection = new SqliteConnection($mainPath);
        $this->mainConnection->exec("ATTACH DATABASE '" . str_replace("'", "''", $runtimePath) . "' AS runtime");
        $this->mainDatabase->method('getDb')->willReturn($this->mainConnection);
        $this->mainDatabase->method('getDatabasePath')->willReturn($mainPath);
        $this->taskDatabase->method('getDatabasePath')->willReturn($runtimePath);
        $this->mainDatabase->method('vacuum')->willReturn(Result::success());
        $this->taskDatabase->method('vacuum')->willReturn(Result::success());
    }

    /** @return iterable<string, array{int}> */
    public static function stopPoints(): iterable
    {
        yield 'history prune' => [12];
        yield 'provider lookup sweep' => [25];
        yield 'search compaction' => [38];
        yield 'main vacuum' => [51];
        yield 'runtime vacuum' => [64];
        yield 'planner statistics' => [77];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stopPoints')]
    public function testStopsBeforeEachLaterDatabaseStep(int $boundary): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
        $deadline->beginSystemRun(5);
        $this->mkvMergeCache->expects(self::once())->method('optimize')->willReturn(Result::success());
        $this->taskRunHistory->expects($boundary >= 25 ? self::once() : self::never())->method('optimize')->willReturn(Result::success());
        $sweep = $this->createMock(MetadataProviderLookupSweep::class);
        $sweep->expects($boundary >= 38 ? self::once() : self::never())->method('run')->willReturn(Result::successWithInt(0));
        $this->providerLookupSweep = $sweep;
        $this->mainDatabase->expects($boundary >= 64 ? self::once() : self::never())->method('vacuum')->willReturn(Result::success());
        $this->taskDatabase->expects($boundary >= 77 ? self::once() : self::never())->method('vacuum')->willReturn(Result::success());
        $this->searchIndexCompactor = $this->createMock(SearchIndexCompactor::class);
        $this->searchIndexCompactor->expects($boundary >= 51 ? self::once() : self::never())->method('compact')->willReturn(Result::successWithInt(0));
        $planner = $this->createMock(PlannerStatisticsRefresher::class);
        $planner->expects(self::never())->method('run');
        $this->plannerStatisticsRefresher = $planner;
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent) use ($clock, $boundary): void {
            if ($percent === $boundary) {
                $clock->advance(6);
            }
        });
        $result = $this->createTask($deadline)->execute($this->createContext(), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isFailure());
        self::assertSame('Stopped after 5 seconds, the time limit per run.', $result->getMessage());
    }

    private function createTask(?\App\Tasks\Execution\TaskDeadline $deadline = null, ?LoggerInterface $checkLogger = null): DatabaseOptimizeSystemTask
    {
        return new DatabaseOptimizeSystemTask(
            $this->mkvMergeCache,
            $this->taskRunHistory,
            $this->mainDatabase,
            $this->taskDatabase,
            $this->searchIndexCompactor,
            $this->plannerStatisticsRefresher,
            self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            deadline: $deadline ?? new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            integrityCheck: new SqliteIntegrityCheck(new SqliteRunnerFactory(), $checkLogger ?? self::createStub(LoggerInterface::class)),
            damageMarker: DatabaseDamageMarker::in($this->runtimeDir),
            providerLookupSweep: $this->providerLookupSweep,
            compaction: $this->compaction,
            byteFormatter: new ByteFormatter(),
        );
    }

    /** Points the main and runtime database doubles at real files, with runtime.db attached as in Tabularr. */
    private function useDatabaseFiles(string $mainPath, string $runtimePath): void
    {
        $this->mainConnection->close();
        $this->mainConnection = new SqliteConnection($mainPath);
        $this->mainConnection->exec("ATTACH DATABASE '" . str_replace("'", "''", $runtimePath) . "' AS runtime");
        $this->mainDatabase = $this->createMock(MainDatabase::class);
        $this->mainDatabase->method('getDb')->willReturn($this->mainConnection);
        $this->mainDatabase->method('getDatabasePath')->willReturn($mainPath);
        $this->taskDatabase = $this->createMock(RuntimeDatabase::class);
        $this->taskDatabase->method('getDatabasePath')->willReturn($runtimePath);
    }

    /**
     * The schedule's run compacts a database only where that gives back a tenth of its file, each
     * database by itself, and says which were compacted and which had too little. Everything else
     * runs all the same.
     */
    public function testTheScheduledRunLeavesADatabaseWithLittleToGiveBackAsItIs(): void
    {
        $this->fillAndEmpty('main.filler', 200, 180);
        $this->fillAndEmpty('runtime.filler', 200, 2);
        $this->vacuumWith(fn(): Result => $this->mainConnection->exec('VACUUM') ? Result::success() : Result::databaseFailure($this->mainConnection->lastErrorMsg()));
        $this->taskDatabase->expects(self::never())->method('vacuum');
        $refresher = $this->createMock(PlannerStatisticsRefresher::class);
        $refresher->expects(self::once())->method('run')->willReturn(Result::successWithInt(1));
        $this->plannerStatisticsRefresher = $refresher;

        $result = $this->createTask()->execute($this->createContext('schedule'), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertMatchesRegularExpression('/^The main database gave \d+ KB back to the disk\. The runtime database stays as it is, because it would give back only \d+ KB, less than a tenth of its size\. /', $result->getMessage());
        self::assertStringEndsWith('1 of 2 databases compacted.', $result->getMessage());
    }

    /** Add Schedule shows the task's description, so it says that a scheduled run can leave a database as it is. */
    public function testTheDescriptionSaysWhatTheScheduledRunLeaves(): void
    {
        self::assertSame(0.1, SettingsRegistry::OPTIMIZE_COMPACT_MIN_FREE_SHARE, 'The description says a tenth.');
        self::assertStringContainsString(
            'A scheduled run vacuums only a database whose file is a tenth free or more.',
            (new TaskRegistry())->get('a5f0a296')?->getDescription() ?? '',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function runsAPersonStarts(): iterable
    {
        yield 'the button' => ['manual'];
        yield 'Run Now on the schedule' => ['schedule-manual'];
        yield 'the command line' => ['cli'];
    }

    /** A run a person starts compacts both databases, however little that gives back. */
    #[\PHPUnit\Framework\Attributes\DataProvider('runsAPersonStarts')]
    public function testARunAPersonStartsAlwaysCompacts(string $origin): void
    {
        $this->mainDatabase->expects(self::once())->method('vacuum')->willReturn(Result::success());
        $this->taskDatabase->expects(self::once())->method('vacuum')->willReturn(Result::success());

        $result = $this->createTask()->execute($this->createContext($origin), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess());
        self::assertStringEndsWith('2 databases compacted.', $result->getMessage());
    }

    /** Other processes are told to wait while the indexes and the databases are compacted, and which database takes no write. */
    public function testOtherProcessesAreToldToWaitOnlyWhileItCompacts(): void
    {
        $lock = $this->runtimeDir . '/database-compaction.lock';
        $held = [];
        $note = static function (string $step, Result $result) use (&$held, $lock): Result {
            $handle = @fopen($lock, 'r');
            $held[$step] = $handle !== false && !flock($handle, LOCK_SH | LOCK_NB)
                ? Json::decodeStoredArrayOrEmpty((string) file_get_contents(dirname($lock) . '/' . AppDataRoot::DATABASE_COMPACTION_STATE))['database'] ?? 'no word'
                : null;

            return $result;
        };
        $this->mkvMergeCache = $this->createMock(MkvMergeMetadataCache::class);
        $this->mkvMergeCache->method('optimize')->willReturnCallback(static fn(): Result => $note('prune', Result::success()));
        $this->searchIndexCompactor = self::createStub(SearchIndexCompactor::class);
        $this->searchIndexCompactor->method('compact')->willReturnCallback(static fn(): Result => $note('indexes', Result::successWithInt(3)));
        $runtimePath = $this->taskDatabase->getDatabasePath();
        $this->taskDatabase = $this->createMock(RuntimeDatabase::class);
        $this->taskDatabase->method('getDatabasePath')->willReturn($runtimePath);
        $this->taskDatabase->method('vacuum')->willReturnCallback(static fn(): Result => $note('runtime', Result::success()));
        $this->vacuumWith(static fn(): Result => $note('main', Result::success()));
        $this->plannerStatisticsRefresher = self::createStub(PlannerStatisticsRefresher::class);
        $this->plannerStatisticsRefresher->method('run')->willReturnCallback(static fn(): Result => $note('statistics', Result::successWithInt(1)));

        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use ($note): void {
            if (str_starts_with($message, 'Vacuumed')) {
                self::assertTrue($note('after ' . $message, Result::success())->isSuccess());
            }
        });

        self::assertTrue($this->createTask()->execute($this->createContext(), $reporter)->isSuccess());

        self::assertSame([
            'prune' => null,
            'indexes' => 'main',
            'main' => 'main',
            'after Vacuumed Main library database.' => '',
            'runtime' => 'runtime',
            'after Vacuumed Runtime database (runtime.db).' => '',
            'statistics' => null,
        ], $held);
    }

    /** Fills a table with rows of 4 KB and deletes the first ones, whose pages stay in the file as free ones. */
    private function fillAndEmpty(string $table, int $rows, int $deleted): void
    {
        $this->mainConnection->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, filler BLOB)");
        $this->mainConnection->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$rows}) INSERT INTO {$table} SELECT i, zeroblob(4000) FROM n");
        $this->mainConnection->exec("DELETE FROM {$table} WHERE id <= {$deleted}");
    }

    /** The main database's double, whose vacuum is `$vacuum`. */
    private function vacuumWith(\Closure $vacuum): void
    {
        $path = $this->mainDatabase->getDatabasePath();
        $this->mainDatabase = $this->createMock(MainDatabase::class);
        $this->mainDatabase->method('getDb')->willReturn($this->mainConnection);
        $this->mainDatabase->method('getDatabasePath')->willReturn($path);
        $this->mainDatabase->method('vacuum')->willReturnCallback($vacuum);
    }

    private function createContext(string $origin = 'manual'): TaskExecutionContext
    {
        return new TaskExecutionContext(
            jobId      : 1,
            taskKey     : TaskKeys::of(DatabaseOptimizeSystemTask::class),
            config     : [],
            targetPaths: [],
            mediaFileId: null,
            triggerSource: $origin,
        );
    }


    // validate()


    public function testValidateAlwaysSucceeds(): void
    {
        $task = $this->createTask();
        $result = $task->validate($this->createContext());
        self::assertTrue($result->isSuccess());
    }


    // execute(). Happy path reaches every database


    public function testExecuteVacuumsMainLibraryAndTasksDatabases(): void
    {
        // The core regression: runtime.db is an ATTACHed schema that a bare `VACUUM`
        // on the main connection never reaches, so it must be vacuumed through its
        // own owner class. The main VACUUM covers the main DB (including the cache
        // tables that live there now).
        $this->mainDatabase->expects(self::once())->method('vacuum')->willReturn(Result::success());
        $this->taskDatabase->expects(self::once())->method('vacuum')->willReturn(Result::success());

        $task = $this->createTask();
        $result = $task->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
    }

    public function testExecuteOptimizesMetadataCacheAndTaskHistory(): void
    {
        $this->mkvMergeCache->expects(self::once())->method('optimize')->willReturn(Result::success());
        $this->taskRunHistory->expects(self::once())->method('optimize')->willReturn(Result::success());

        $task = $this->createTask();
        $result = $task->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
    }


    // execute(). Failures are surfaced, never swallowed


    /**
     * Damage in runtime.db is named as runtime.db, with what repairs it, and never with the advice
     * to restore a backup, which holds no runtime.db. A report from a failed query that named both
     * files of the connection is narrowed to the damaged one.
     */
    public function testDamageStopsThePassBeforeAnythingWritesAndRaisesTheMarker(): void
    {
        $mainPath = DatabaseFileFixtures::usable($this->runtimeDir . '/sound-tabularr.db');
        $runtimePath = DatabaseFileFixtures::dataDamaged($this->runtimeDir . '/damaged-runtime.db');
        DatabaseDamageMarker::in($this->runtimeDir)->record([$mainPath, $runtimePath], 'database disk image is malformed');
        $this->useDatabaseFiles($mainPath, $runtimePath);
        $this->mainDatabase->expects(self::never())->method('vacuum');
        $this->mkvMergeCache = $this->createMock(MkvMergeMetadataCache::class);
        $this->mkvMergeCache->expects(self::never())->method('optimize');
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $message];
        });

        $result = $this->createTask()->execute($this->createContext(), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        $this->mainConnection->close();

        self::assertTrue($result->isDatabaseFailure());
        self::assertStringStartsWith(NameMark::fromStars('*Optimize Databases* stopped before changing anything, because damaged-runtime.db is damaged. SQLite said: '), $result->getMessage());
        self::assertStringEndsWith(' ' . DatabaseDamageHealthCheck::RUNTIME_REPAIR, $result->getMessage());
        self::assertStringNotContainsString('Restore a recent backup', $result->getMessage());
        self::assertSame(['failed', $result->getMessage()], end($events));
        self::assertSame([$runtimePath], DatabaseDamageMarker::in($this->runtimeDir)->read()['databases'] ?? null);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function damagedLeaves(): iterable
    {
        yield 'tabularr.db alone' => [true, false];
        yield 'runtime.db alone' => [false, true];
        yield 'both files' => [true, true];
    }

    /**
     * A damaged leaf page stops SQLite's check with "malformed" instead of returning rows. Each
     * file is checked on its own connection, where no other statement runs between the failure
     * and its reading, so the answer counts as that file's damage, and the report and the
     * marker name the damaged files and no other, with the advice that fits each.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('damagedLeaves')]
    public function testADamagedLeafPageThatStopsTheCheckIsNamedAsThatFilesDamage(bool $mainIsDamaged, bool $runtimeIsDamaged): void
    {
        $mainPath = $mainIsDamaged
            ? DatabaseFileFixtures::leafDamaged($this->runtimeDir . '/leaf-tabularr.db')
            : DatabaseFileFixtures::usable($this->runtimeDir . '/leaf-tabularr.db');
        $runtimePath = $runtimeIsDamaged
            ? DatabaseFileFixtures::leafDamaged($this->runtimeDir . '/leaf-runtime.db')
            : DatabaseFileFixtures::usable($this->runtimeDir . '/leaf-runtime.db');
        DatabaseDamageMarker::in($this->runtimeDir)->record([$mainPath, $runtimePath], 'database disk image is malformed');
        $this->useDatabaseFiles($mainPath, $runtimePath);
        $this->mainDatabase->expects(self::never())->method('vacuum');
        $this->mkvMergeCache = $this->createMock(MkvMergeMetadataCache::class);
        $this->mkvMergeCache->expects(self::never())->method('optimize');
        // A worker lands each error line in runtime.events through the shared connection.
        $logger = new FaultRunningLogger(function (): void {
            $this->mainConnection->querySingle('SELECT 1');
        });

        $result = $this->createTask(checkLogger: $logger)->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        $this->mainConnection->close();

        $names = implode(' and ', array_merge($mainIsDamaged ? ['leaf-tabularr.db'] : [], $runtimeIsDamaged ? ['leaf-runtime.db'] : []));
        $verb = $mainIsDamaged && $runtimeIsDamaged ? ' are' : ' is';
        self::assertTrue($result->isDatabaseFailure(), $result->getMessage());
        self::assertStringStartsWith(NameMark::fromStars('*Optimize Databases* stopped before changing anything, because ') . $names . $verb . ' damaged. SQLite said: database disk image is malformed', $result->getMessage());
        self::assertSame($mainIsDamaged, str_contains($result->getMessage(), 'Restore a recent backup'));
        self::assertSame($runtimeIsDamaged, str_ends_with($result->getMessage(), ' ' . DatabaseDamageHealthCheck::RUNTIME_REPAIR));
        self::assertSame(
            array_merge($mainIsDamaged ? [$mainPath] : [], $runtimeIsDamaged ? [$runtimePath] : []),
            DatabaseDamageMarker::in($this->runtimeDir)->read()['databases'] ?? null,
        );
    }

    /**
     * A file that cannot be checked, here because another connection holds it locked, does not
     * stop the check of the other file, so damage in the other file is still named, and the
     * marker keeps the file that could not be checked.
     */
    public function testAFileThatCannotBeCheckedDoesNotStopTheCheckOfTheOther(): void
    {
        $mainPath = DatabaseFileFixtures::usable($this->runtimeDir . '/held-tabularr.db');
        $runtimePath = DatabaseFileFixtures::leafDamaged($this->runtimeDir . '/leaf-runtime.db');
        DatabaseDamageMarker::in($this->runtimeDir)->record([$mainPath, $runtimePath], 'database disk image is malformed');
        $this->useDatabaseFiles($mainPath, $runtimePath);
        $holder = new SqliteConnection($mainPath);
        $holder->exec('PRAGMA locking_mode=EXCLUSIVE');
        $holder->exec('BEGIN EXCLUSIVE');
        $holder->exec("INSERT INTO t(v) VALUES ('held')");

        $result = $this->createTask()->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        $holder->exec('ROLLBACK');
        $holder->close();
        $this->mainConnection->close();

        self::assertTrue($result->isDatabaseFailure(), $result->getMessage());
        self::assertStringStartsWith(NameMark::fromStars('*Optimize Databases* stopped before changing anything, because leaf-runtime.db is damaged. SQLite said: database disk image is malformed'), $result->getMessage());
        self::assertStringContainsString('. Tabularr also could not check held-tabularr.db, and the log says why. ', $result->getMessage());
        self::assertSame([$mainPath, $runtimePath], DatabaseDamageMarker::in($this->runtimeDir)->read()['databases'] ?? null);
    }

    /** A check that could not run proves nothing, so the marker stays as it was and no step runs. */
    public function testAFileThatCannotBeCheckedWithNoDamageFoundLeavesTheMarker(): void
    {
        $mainPath = DatabaseFileFixtures::usable($this->runtimeDir . '/held-tabularr.db');
        $runtimePath = DatabaseFileFixtures::usable($this->runtimeDir . '/sound-runtime.db');
        DatabaseDamageMarker::in($this->runtimeDir)->record([$mainPath, $runtimePath], 'database disk image is malformed');
        $this->useDatabaseFiles($mainPath, $runtimePath);
        $this->mainDatabase->expects(self::never())->method('vacuum');
        $holder = new SqliteConnection($mainPath);
        $holder->exec('PRAGMA locking_mode=EXCLUSIVE');
        $holder->exec('BEGIN EXCLUSIVE');
        $holder->exec("INSERT INTO t(v) VALUES ('held')");

        $result = $this->createTask()->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        $holder->exec('ROLLBACK');
        $holder->close();
        $this->mainConnection->close();

        self::assertTrue($result->isDatabaseFailure(), $result->getMessage());
        self::assertSame(NameMark::fromStars('*Optimize Databases* stopped before changing anything, because Tabularr could not check held-tabularr.db, and the log says why.'), $result->getMessage());
        self::assertSame([$mainPath, $runtimePath], DatabaseDamageMarker::in($this->runtimeDir)->read()['databases'] ?? null);
    }

    public function testASoundCheckClearsAnEarlierMarker(): void
    {
        $marker = DatabaseDamageMarker::in($this->runtimeDir);
        $marker->record(['/data/tabularr.db'], 'malformed');

        $result = $this->createTask()->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($marker->read());
    }

    public function testExecuteFailsWhenACacheOptimizeFails(): void
    {
        $this->mkvMergeCache = $this->createMock(MkvMergeMetadataCache::class);
        $this->mkvMergeCache->method('optimize')->willReturn(Result::databaseFailure('boom'));

        $result = $this->createTask()->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('mkvmerge metadata cache', $result->getMessage());
    }

    public function testExecuteFailsWhenMainLibraryVacuumFails(): void
    {
        $this->mainDatabase = $this->createMock(MainDatabase::class);
        $this->mainDatabase->method('getDb')->willReturn($this->mainConnection);
        $this->mainDatabase->method('vacuum')->willReturn(Result::databaseFailure('boom'));

        $task = $this->createTask();
        $result = $task->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Main library database', $result->getMessage());
    }

    public function testExecuteFailsWhenTasksDatabaseVacuumFails(): void
    {
        $this->taskDatabase = $this->createMock(RuntimeDatabase::class);
        $this->taskDatabase->method('vacuum')->willReturn(Result::databaseFailure('boom'));

        $task = $this->createTask();
        $result = $task->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Runtime database (runtime.db)', $result->getMessage());
    }

    /**
 * The statistics refresh runs after the vacuums, so it is the step a failure earlier in
 * the task would strand. And the one whose own failure could most easily be swallowed,
 * being last.
 */
    public function testExecuteFailsWhenThePlannerStatisticsRefreshFails(): void
    {
        $this->plannerStatisticsRefresher = self::createStub(PlannerStatisticsRefresher::class);
        $this->plannerStatisticsRefresher->method('run')->willReturn(Result::databaseFailure('boom'));

        $task = $this->createTask();
        $result = $task->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Query planner statistics', $result->getMessage());
    }

    /** `VACUUM` never touches `sqlite_stat1`, so the refresh must actually be reached. */
    public function testExecuteRefreshesThePlannerStatistics(): void
    {
        $refresher = $this->createMock(PlannerStatisticsRefresher::class);
        $refresher->expects(self::once())->method('run')->willReturn(Result::successWithInt(171));
        $this->plannerStatisticsRefresher = $refresher;

        $task = $this->createTask();
        $result = $task->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertStringContainsString('refreshed the statistics that keep lists fast', $result->getMessage());
    }

    public function testExecuteReportsAllFailingStepsTogether(): void
    {
        $this->mkvMergeCache = $this->createMock(MkvMergeMetadataCache::class);
        $this->mkvMergeCache->method('optimize')->willReturn(Result::databaseFailure('boom'));
        $this->taskDatabase = $this->createMock(RuntimeDatabase::class);
        $this->taskDatabase->method('vacuum')->willReturn(Result::databaseFailure('boom'));

        $result = $this->createTask()->execute($this->createContext(), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('mkvmerge metadata cache', $result->getMessage());
        self::assertStringContainsString('Runtime database (runtime.db)', $result->getMessage());
    }
}
