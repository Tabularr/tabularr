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
use Tests\Support\Tasks\UsesScriptTaskDatabase;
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
    use UsesScriptTaskDatabase;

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

    /**
     * Every task a worker knows, each built-in task and a person's script task, has the definition
     * that loading every class gives, field by field: the same key, class, name, options, and
     * declarations, so a run never takes options, a name, or a class from the file that its task's
     * own class does not give.
     */
    public function testEveryDefinitionAWorkerReadsIsTheOneTheClassesGive(): void
    {
        $this->openScriptTaskDatabase();
        try {
            $this->recordScript('find-big.php', 'a1b2c3d4', 'Find Big Files');
            $this->switchOnScript('find-big.php');

            $starter = new TaskRegistry($this->scriptCatalog(), $this->cache(readHere: false));
            $synced = (new TaskCatalogTable($this->library, new SqliteRunnerFactory(), $this->logger, $starter, $this->cache(readHere: false), new ResultHandler($this->logger)))->sync();
            self::assertTrue($synced->isSuccess(), $synced->getMessage());
            self::assertNotNull($this->cache(readHere: true)->read(), 'the worker reads the file the sync wrote');

            $classes = new TaskRegistry($this->scriptCatalog())->all();
            $worker = new TaskRegistry($this->scriptCatalog(), $this->cache(readHere: true))->all();

            self::assertSame(array_keys($classes), array_keys($worker));
            self::assertArrayHasKey('a1b2c3d4', $worker, 'the script task is among them');
            self::assertGreaterThan(150, count($worker), 'every built-in task is among them');
            foreach ($classes as $key => $definition) {
                self::assertEquals($definition, $worker[$key], 'task ' . $key . ', ' . $definition->getLabel());
                self::assertSame($definition->getClassName(), $worker[$key]->getClassName(), 'task ' . $key);
                self::assertSame($definition->getDefaultOptions(), $worker[$key]->getDefaultOptions(), 'task ' . $key);
                self::assertSame($definition->getOptionsSchema(), $worker[$key]->getOptionsSchema(), 'task ' . $key);
            }
        } finally {
            $this->closeScriptTaskDatabase();
        }
    }

    /**
     * A worker that finds no file, an empty one, one cut short, or a folder at its name, such as
     * a worker that starts before the web server or the background runner wrote it, or one whose
     * data root it cannot read, reads every class and runs every task as before.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableFiles')]
    public function testAWorkerWithoutAUsableFileReadsEveryClass(string $case): void
    {
        self::assertTrue($this->cache(readHere: false)->write(new TaskRegistry()->userTaskDefinitions())->isSuccess());
        $file = (glob($this->runtimeDir . '/task-definitions-*') ?: [''])[0];
        $written = (string) file_get_contents($file);
        match ($case) {
            'missing' => unlink($file),
            'empty' => file_put_contents($file, ''),
            'cut short' => file_put_contents($file, substr($written, 0, intdiv(strlen($written), 2))),
            'stamp only' => file_put_contents($file, strstr($written, "\n", true) . "\n"),
            default => unlink($file) && mkdir($file),
        };

        self::assertNull($this->cache(readHere: true)->read(), $case);
        self::assertSame(serialize(new TaskRegistry()->all()), serialize(new TaskRegistry(null, $this->cache(readHere: true))->all()), $case);
    }

    /** @return iterable<string, array{string}> */
    public static function unusableFiles(): iterable
    {
        foreach (['missing', 'empty', 'cut short', 'stamp only', 'a folder'] as $case) {
            yield $case => [$case];
        }
    }

    /**
     * On Windows a file another process has open cannot be replaced, and a worker that starts
     * reads the file while the web server's threads and the background runner write it when they
     * boot. A write that meets a reader waits for it, rather than failing with a warning the
     * person sees on the Events page. Elsewhere the rename never waits.
     */
    public function testAWriteWaitsForAWorkerThatIsReadingTheFile(): void
    {
        $definitions = new TaskRegistry()->userTaskDefinitions();
        self::assertTrue($this->cache(readHere: false)->write($definitions)->isSuccess());
        $file = (glob($this->runtimeDir . '/task-definitions-*') ?: [''])[0];
        $opened = $file . '.opened';
        $reader = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "rb"); touch($argv[2]); usleep(150000); fclose($h);', $file, $opened], [], $pipes);
        self::assertIsResource($reader);
        for ($i = 0; $i < 200 && !is_file($opened); $i++) {
            usleep(10000);
        }
        self::assertFileExists($opened, 'fixture assumption: the reader holds the file open');

        $written = $this->cache(readHere: false)->write(array_reverse($definitions));
        proc_close($reader);

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertEquals(array_reverse($definitions), $this->cache(readHere: true)->read());
    }

    /**
     * 966 2: the background runner's sync reads the definitions from the file while it is current and
     * leaves the file as it is. A runner that finds none, or one of other code, reads the classes and
     * writes the file, so the runner after it finds it.
     */
    public function testTheBackgroundRunnersSyncReadsTheFileAndWritesItOnlyWhenItIsNotCurrent(): void
    {
        $sync = function (): TaskRegistry {
            $registry = new TaskRegistry(null, $this->cache(readHere: true));
            $synced = (new TaskCatalogTable($this->library, new SqliteRunnerFactory(), $this->logger, $registry, $this->cache(readHere: true), new ResultHandler($this->logger)))->sync();
            self::assertTrue($synced->isSuccess(), $synced->getMessage());

            return $registry;
        };
        self::assertFalse($sync()->readUserTasksFromFile(), 'The first runner of a new install finds no file.');
        $file = (glob($this->runtimeDir . '/task-definitions-*') ?: [''])[0];
        self::assertFileExists($file);
        touch($file, 1_000_000_000);
        clearstatcache();

        $second = $sync();

        self::assertTrue($second->readUserTasksFromFile());
        self::assertSame(1_000_000_000, filemtime($file), 'A file that is current is not written again.');
        self::assertSame(serialize(new TaskRegistry()->all()), serialize($second->all()));

        file_put_contents($file, 'tabularr-task-definitions of-another-version' . substr((string) file_get_contents($file), 58));
        self::assertFalse($sync()->readUserTasksFromFile(), 'A file of other code is not read.');
        self::assertNotNull($this->cache(readHere: true)->read(), 'It is written again.');
    }

    /** 966 3: the file is the task workers' and the background runner's, and every other process reads the classes. */
    public function testATaskWorkerAndTheBackgroundRunnerReadTheFile(): void
    {
        $argv = $GLOBALS['argv'] ?? null;
        try {
            $reads = [];
            foreach (['task-worker.php', 'background-runner.php', 'run.php', 'library-scan.php'] as $script) {
                $GLOBALS['argv'] = ['/opt/tabularr/bin/' . $script];
                $reads[$script] = TaskDefinitionCache::readsInThisProcess();
            }
        } finally {
            $GLOBALS['argv'] = $argv;
        }

        self::assertSame(['task-worker.php' => true, 'background-runner.php' => true, 'run.php' => false, 'library-scan.php' => false], $reads);
    }

    /**
     * 966 3: a change to any file of the app a definition is made from, here one no list names, makes
     * the file hold nothing for the changed code, and so does the file's removal.
     */
    public function testAChangeToAnyLoadedFileMakesTheFileHoldNothing(): void
    {
        $source = $this->createTemporaryDirectory('app-source');
        $options = $source . '/Options' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($options, '<?php return 1;');
        require $options;
        $cache = fn(): TaskDefinitionCache => new TaskDefinitionCache($this->runtimeDir, self::PROGRAM_DIR, TaskRegistry::userTaskDir(), true, $source);
        self::assertTrue($cache()->write(new TaskRegistry()->userTaskDefinitions())->isSuccess());
        self::assertNotNull($cache()->read());

        file_put_contents($options, '<?php return 2;');
        self::assertNull($cache()->read(), 'a changed file');
        file_put_contents($options, '<?php return 1;');
        self::assertNotNull($cache()->read());
        unlink($options);
        self::assertNull($cache()->read(), 'a removed file');
    }

    /**
     * 966 3: every file of the app that a process loads to read the definitions from the classes is
     * one the file names, so no definition reads a file whose change a worker would miss. A process
     * of its own loads them, because this one has loaded them already.
     */
    public function testTheFileNamesEveryFileADefinitionReads(): void
    {
        $script = $this->createTemporaryDirectory('definition-sources') . '/read.php';
        file_put_contents($script, '<?php
            require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';
            \App\Connections\Registry\ConnectionTypes::install(\App\Kernel\Definitions\ConnectionsDefinitions::MODULES);
            $definitions = new \App\Tasks\Execution\TaskRegistry()->userTaskDefinitions();
            $read = get_included_files();
            $written = new \App\Tasks\Execution\TaskDefinitionCache($argv[1], $argv[2], \App\Tasks\Execution\TaskRegistry::userTaskDir(), false)->write($definitions);
            echo json_encode([$written->isSuccess(), $read]);
        ');
        $output = (string) shell_exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, $script, $this->runtimeDir, self::PROGRAM_DIR])));
        $answer = json_decode($output, true);
        self::assertIsArray($answer, $output);
        [$written, $read] = $answer;
        self::assertTrue($written);
        self::assertIsArray($read);
        $root = str_replace('\\', '/', dirname(__DIR__, 4)) . '/src/';
        $read = array_map(static fn(mixed $file): string => str_replace('\\', '/', is_string($file) ? $file : ''), $read);
        $ofTheApp = array_map(static fn(string $file): string => substr($file, strlen($root)), array_values(array_filter($read, static fn(string $file): bool => str_starts_with($file, $root))));

        $named = explode('|', explode("\n", (string) file_get_contents((glob($this->runtimeDir . '/task-definitions-*') ?: [''])[0]), 3)[1]);

        self::assertSame([], array_values(array_diff($ofTheApp, $named)));
        foreach (['Library/Artwork/ArtworkExportOptions.php', 'Connections/Registry/ConnectionTypeCatalog.php', 'Tasks/Contracts/ChangesMediaServer.php'] as $file) {
            self::assertContains($file, $named);
        }
        self::assertNotNull($this->cache(readHere: true)->read(), 'A process that loaded other files reads it.');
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
