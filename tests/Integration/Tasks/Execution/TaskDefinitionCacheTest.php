<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Execution;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskCatalogTable;
use App\Tasks\Execution\TaskDefinitionCache;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Convert\Remux;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A task worker reads the user tasks' definitions from the file the processes that start runs
 * write, and loads only the class of the run it runs. The web server and the background runner
 * still bring `runtime.tasks` up to the task classes when they boot, so a new or changed task,
 * a user task included, reaches the catalog as it did when the worker synced it too.
 */
final class TaskDefinitionCacheTest extends TestCase
{
    use CreatesMigratedJobDatabase;
    use CreatesTemporaryDirectories;

    private string $runtimeDir;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->runtimeDir = $this->createTemporaryDirectory('task-definitions') . '/runtime';
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** The sync of a process that starts runs writes the file, and a worker reads every definition the classes give. */
    public function testAWorkerReadsTheDefinitionsTheSyncWrote(): void
    {
        $starter = new TaskRegistry(null, $this->cache(readHere: false));
        $synced = (new TaskCatalogTable($this->library, new SqliteRunnerFactory(), $this->logger, $starter, $this->cache(readHere: false), new ResultHandler($this->logger)))->sync();
        self::assertTrue($synced->isSuccess(), $synced->getMessage());

        $worker = new TaskRegistry(null, $this->cache(readHere: true));

        self::assertSame(serialize(new TaskRegistry()->all()), serialize($worker->all()));
        self::assertSame('Remux', $worker->get(TaskKeys::of(Remux::class))?->getLabel());
        self::assertSame(count($starter->all()), $this->db->querySingle('SELECT COUNT(*) FROM runtime.tasks'));
    }

    /** A worker never writes the file, so its own reading cannot replace the classes' reading. */
    public function testAWorkersSyncWritesNoFile(): void
    {
        $worker = new TaskRegistry(null, $this->cache(readHere: true));
        $synced = (new TaskCatalogTable($this->library, new SqliteRunnerFactory(), $this->logger, $worker, $this->cache(readHere: true), new ResultHandler($this->logger)))->sync();

        self::assertTrue($synced->isSuccess(), $synced->getMessage());

        self::assertSame([], glob($this->runtimeDir . '/task-definitions-*') ?: []);
    }

    /**
     * A file written for other code, such as a task file changed since, or another program
     * folder on the same data root, holds nothing for this worker, which then reads the classes.
     */
    public function testAFileOfOtherCodeHoldsNothing(): void
    {
        $tasks = $this->createTemporaryDirectory('user-tasks');
        mkdir($tasks . '/Convert');
        file_put_contents($tasks . '/Convert/Remux.php', '<?php // one');
        self::assertTrue($this->cache(readHere: false, userTaskDir: $tasks)->write(new TaskRegistry()->userTaskDefinitions())->isSuccess());
        self::assertNotNull($this->cache(readHere: true, userTaskDir: $tasks)->read());

        file_put_contents($tasks . '/Convert/Remux.php', '<?php // two');
        self::assertNull($this->cache(readHere: true, userTaskDir: $tasks)->read(), 'a changed task file');
        self::assertNull(new TaskDefinitionCache($this->runtimeDir, '/another/program', $tasks, true)->read(), 'another program folder');

        file_put_contents((glob($this->runtimeDir . '/task-definitions-*') ?: [''])[0], 'damaged');
        self::assertNull($this->cache(readHere: true, userTaskDir: $tasks)->read(), 'a damaged file');
    }

    /**
     * A worker that runs one task loads that task's class and no other user task class, which
     * is what the file is for. It runs in a process of its own, because this one has loaded
     * every task class already.
     */
    public function testAWorkerLoadsOnlyTheClassOfItsRun(): void
    {
        self::assertTrue($this->cache(readHere: false)->write(new TaskRegistry()->userTaskDefinitions())->isSuccess());
        $script = $this->createTemporaryDirectory('worker-classes') . '/worker.php';
        file_put_contents($script, '<?php
            require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';
            \App\Connections\Registry\ConnectionTypes::install(\App\Kernel\Definitions\ConnectionsDefinitions::MODULES);
            $cache = new \App\Tasks\Execution\TaskDefinitionCache($argv[1], $argv[2], \App\Tasks\Execution\TaskRegistry::userTaskDir(), true);
            $registry = new \App\Tasks\Execution\TaskRegistry(null, $cache);
            $definition = $registry->get($argv[3]);
            class_exists($definition->getClassName());
            $registry->conflictingTaskKeys($definition);
            $registry->mutatingTaskKeys();
            echo json_encode(array_values(array_filter(get_declared_classes(), static fn(string $c): bool => str_starts_with($c, "App\\\\Tasks\\\\User\\\\"))));
        ');

        $output = shell_exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, $script, $this->runtimeDir, self::PROGRAM_DIR, TaskKeys::of(Remux::class)])));

        self::assertSame([Remux::class], json_decode((string) $output, true), (string) $output);
    }

    /** The web server and the background runner bring the catalog up to the classes when they boot, and the worker does not. */
    public function testTheProcessesThatStartRunsSyncTheCatalog(): void
    {
        $bin = dirname(__DIR__, 4) . '/bin/';

        self::assertStringContainsString('$taskCatalog->sync()', (string) file_get_contents($bin . 'background-runner.php'));
        self::assertStringNotContainsString('TaskCatalogTable', (string) file_get_contents($bin . 'task-worker.php'));
        self::assertStringContainsString('taskCatalogTable->sync()', (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Services/WebRuntimeBootstrapper.php'));
    }

    private const string PROGRAM_DIR = '/srv/tabularr';

    private function cache(bool $readHere, ?string $userTaskDir = null): TaskDefinitionCache
    {
        return new TaskDefinitionCache($this->runtimeDir, self::PROGRAM_DIR, $userTaskDir ?? TaskRegistry::userTaskDir(), $readHere);
    }
}
