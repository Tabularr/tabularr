<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\Scripts\ScriptTaskCatalog;
use App\Tasks\Scripts\ScriptTaskChangeNotifier;
use App\Tasks\Scripts\ScriptTaskDeclaration;
use App\Tasks\Scripts\ScriptTaskMasterSwitch;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use App\Tasks\Scripts\ScriptTaskRepository;
use App\Tasks\Scripts\ScriptTaskSwitch;
use Tests\Support\Logging\SpyLogger;

/**
 * An in-memory database on the real schema with `script_tasks` and `cache_versions`, and the
 * repository, catalog and switch over it. Each {@see workerCache()} is the cache of one more
 * worker, and {@see scriptSwitch()} records the jobs it fails in `$failedScriptJobs`.
 */
trait UsesScriptTaskDatabase
{
    private SqliteConnection $scriptDb;
    private MainDatabase $scriptMain;
    private SpyLogger $scriptLogger;
    private ScriptTaskRepository $scripts;
    /** @var list<array{int, string, ?string}> Each job a switch failed: its id, status and message. */
    private array $failedScriptJobs = [];
    /** What the master switch of {@see scriptMasterSwitch()} answers. */
    private bool $scriptTasksOn = true;

    private function openScriptTaskDatabase(): void
    {
        $this->scriptDb = new SqliteConnection(':memory:');
        $this->scriptDb->exec("ATTACH DATABASE ':memory:' AS runtime");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->scriptDb);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $this->scriptMain = $main;
        $this->scriptLogger = new SpyLogger();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $this->scriptLogger)))->create();
        (new RuntimeSchema())->ensure($this->scriptDb);
        (new CacheSchema($this->scriptLogger))->ensure($this->scriptDb)->log(new ResultHandler($this->scriptLogger), __METHOD__);
        $this->scripts = $this->scriptRepository($this->workerCache());
    }

    private function closeScriptTaskDatabase(): void
    {
        $this->scriptDb->close();
    }

    /** The cache one worker process holds, over the shared version counters. */
    private function workerCache(): VersionedCache
    {
        return new VersionedCache(
            new CacheVersionRepository($this->scriptMain, $this->scriptLogger, new SqliteRunnerFactory()),
            $this->scriptLogger,
            new DatabaseEpoch(sys_get_temp_dir() . '/script-task-epoch-never-written'),
        );
    }

    /** A master switch that answers {@see $scriptTasksOn} at each ask, so a test flips it mid-way. */
    private function scriptMasterSwitch(): ScriptTaskMasterSwitch
    {
        $masterSwitch = self::createStub(ScriptTaskMasterSwitch::class);
        $masterSwitch->method('isOn')->willReturnCallback(fn(): bool => $this->scriptTasksOn);

        return $masterSwitch;
    }

    private function scriptRepository(VersionedCache $cache): ScriptTaskRepository
    {
        return new ScriptTaskRepository($this->scriptMain, new SqliteRunnerFactory(), $this->scriptLogger, $cache, new ResultHandler($this->scriptLogger));
    }

    private function scriptCatalog(?VersionedCache $cache = null): ScriptTaskCatalog
    {
        $cache ??= $this->workerCache();

        return new ScriptTaskCatalog($this->scriptRepository($cache), $cache, new ResultHandler($this->scriptLogger), $this->scriptLogger, $this->scriptMasterSwitch());
    }

    /**
     * A switch over this database whose queue holds $queued under each task key.
     *
     * @param array<string, list<int>> $queued
     */
    private function scriptSwitch(array $queued = [], ?ScriptTaskChangeNotifier $notifier = null): ScriptTaskSwitch
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('queuedJobIds')->willReturnCallback(static fn(string $taskKey): Result => Result::successWithArray($queued[$taskKey] ?? []));
        $jobs = self::createStub(TaskJobLifecycleRepository::class);
        $jobs->method('markFinished')->willReturnCallback(function (int $jobId, string $status, ?string $error = null): Result {
            $this->failedScriptJobs[] = [$jobId, $status, $error];
            return Result::success();
        });
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());
        $catalog = $this->scriptCatalog();

        return new ScriptTaskSwitch(
            $this->scripts,
            $catalog,
            $queue,
            $jobs,
            $publisher,
            new ResultHandler($this->scriptLogger),
            $this->scriptLogger,
            $notifier ?? self::createStub(ScriptTaskChangeNotifier::class),
            new TaskRegistry($catalog),
        );
    }

    private function switchOnScript(string $fileName): void
    {
        $switched = $this->scripts->switchOn($fileName, $this->probedSha256($fileName));
        self::assertTrue($switched->isSuccess(), $switched->getMessage());
    }

    /** The fingerprint the latest check of $fileName recorded, which switching on approves. */
    private function probedSha256(string $fileName): string
    {
        $row = $this->scripts->find($fileName);
        self::assertTrue($row->isSuccess(), $row->getMessage());

        return (string) $row->getValue()?->probeSha256;
    }

    /** Records an accepted probe of $fileName declaring a finder with this key and label. */
    private function recordScript(string $fileName, string $key, string $label, string $sha256 = 'aa'): void
    {
        $class = 'Tabularr\\ScriptTasks\\' . pathinfo($fileName, PATHINFO_FILENAME);
        $task = new Task(key: $key, label: $label, writesFiles: false, category: 'find', mutatesFiles: false);
        $recorded = $this->scripts->recordProbe(new ScriptTaskProbeAnswer($fileName, $sha256, new ScriptTaskDeclaration($class, $task), null));
        self::assertTrue($recorded->isSuccess(), $recorded->getMessage());
    }
}
