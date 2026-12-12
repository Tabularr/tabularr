<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Process\CommandLine;
use App\Core\Process\WindowsProcessTree;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A task worker that another task worker starts on Windows leaves the starter's process tree.
 *
 * Stop on Windows ends the whole process tree of a run's worker, which {@see WindowsProcessTree}
 * walks by parent process id, and a task can start another task while it runs. A worker started
 * with `proc_open()` stays a child of its starter for its whole life, so stopping the first task
 * also ended the second, whose run then failed with "The task could not start". This starts a
 * real starter process that spawns its worker as {@see \App\Tasks\Execution\TaskWorkerLauncher}
 * does on Windows, ends the starter's tree, and asks whether the worker still runs.
 */
final class TaskWorkerWindowsProcessTreeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * How long the worker's pid file and the starter's spawned.txt are waited for. They take about
     * 235 ms through PowerShell on a quiet machine, and over 20 s in a landing on a busy one.
     */
    private const int PID_WAIT_SECONDS = 60;

    /** How long the worker runs, which outlasts the longest wait for its pid file and spawned.txt. */
    private const int WORKER_SECONDS = 2 * self::PID_WAIT_SECONDS;

    /** How long worker.log is waited for, which the ended worker and its cmd.exe hold until each has exited. */
    private const int EXIT_WAIT_SECONDS = 20;

    public function testStoppingTheStarterLeavesTheWorkerItStartedRunning(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('A process tree by parent process id is how Windows ends a run.');
        }
        $dir = $this->createTemporaryDirectory('worker-tree');
        $pidFile = $dir . '/worker.pid';
        file_put_contents($dir . '/worker.php', '<?php file_put_contents($argv[1] . ".tmp", (string) getmypid()); rename($argv[1] . ".tmp", $argv[1]); sleep(' . self::WORKER_SECONDS . ');');
        $worker = CommandLine::fromPrefix([PHP_BINARY])->with($dir . '/worker.php', $pidFile)->render();
        // The starter writes spawned.txt once spawnOnWindows() has returned, which is when the
        // PowerShell that started the worker's cmd.exe has exited. Until then that PowerShell is
        // in the starter's tree with the worker below it, as spawnOnWindows() says, so the worker's
        // pid file alone is not the moment to end the starter: on a busy machine the worker wrote
        // it while PowerShell was still exiting, and the stop ended the worker with PowerShell.
        $spawnedFile = $dir . '/spawned.txt';
        file_put_contents($dir . '/starter.php', '<?php require $argv[1];'
            . ' putenv("TABULARR_DATA_DIR=" . $argv[2]);'
            . ' $spawn = \App\Tasks\Execution\TaskWorkerLauncher::spawnOnWindows($argv[3], $argv[2] . "/worker.log", []);'
            . ' file_put_contents($argv[2] . "/spawned.tmp", $spawn->isSuccess() ? "spawned" : $spawn->getMessage());'
            . ' rename($argv[2] . "/spawned.tmp", $argv[2] . "/spawned.txt");'
            . ' sleep(60);');
        $starter = proc_open(
            [PHP_BINARY, $dir . '/starter.php', dirname(__DIR__, 4) . '/vendor/autoload.php', $dir, $worker],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', $dir . '/starter.err', 'a']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($starter);
        $workerPid = 0;

        try {
            $deadline = microtime(true) + self::PID_WAIT_SECONDS;
            while ((!is_file($pidFile) || !is_file($spawnedFile)) && microtime(true) < $deadline) {
                usleep(50_000);
            }
            self::assertFileExists($pidFile, (string) @file_get_contents($dir . '/starter.err'));
            self::assertFileExists($spawnedFile, (string) @file_get_contents($dir . '/starter.err'));
            self::assertSame('spawned', file_get_contents($spawnedFile));
            $workerPid = (int) file_get_contents($pidFile);

            self::assertTrue(WindowsProcessTree::terminate((int) proc_get_status($starter)['pid']));

            self::assertFalse(proc_get_status($starter)['running'], 'the starter was ended');
            self::assertTrue(ProcessUtils::isAlive($workerPid), 'the worker the starter started still runs');
        } finally {
            proc_terminate($starter);
            proc_close($starter);
            if ($workerPid > 0) {
                WindowsProcessTree::terminate($workerPid);
            }
            // The worker writes its output to a .part file beside worker.log, which the cmd.exe that
            // started it appends to worker.log and then deletes once the worker has ended. Windows
            // removes no file a process holds, and a folder listed while that cmd.exe still runs
            // would name a .part file it deletes, so the temporary folder is removed only after
            // the .part file is gone and nothing holds worker.log.
            $deadline = microtime(true) + self::EXIT_WAIT_SECONDS;
            while ((glob($dir . '/worker.log.*.part') !== [] || !self::released($dir . '/worker.log')) && microtime(true) < $deadline) {
                usleep(50_000);
            }
        }
        self::assertFileDoesNotExist($dir . '/worker.log', 'nothing holds worker.log once the worker has ended');
    }

    /**
     * Whether no process holds the file open any more, which a rename tells, because it needs the
     * file's delete access and Windows refuses that while a process holds the file. The renamed
     * file stays in the folder, which is removed with it.
     */
    private static function released(string $file): bool
    {
        return !is_file($file) || @rename($file, $file . '.released');
    }
}
