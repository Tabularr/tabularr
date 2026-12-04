<?php

declare(strict_types=1);

namespace Tests\Integration\MediaInfo;

use App\Core\Process\PhpCliCommand;
use App\Core\Process\WindowsProcessTree;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Canceling a task ends its worker's process group on Linux and its process tree on Windows,
 * as {@see \App\Tasks\Execution\TaskLifecycleService::terminateProcess()} does. A mediainfo read
 * is a plain child of the process that runs the scan, so it ends with it. A read started in a
 * session or group of its own would read on after the Cancel, for up to its deadline.
 */
final class MediaInfoReadCancelTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Runs the read pool on one file the stand-in hangs on, as a scan's worker would. */
    private const string SCAN = <<<'PHP'
        <?php
        [, $root, $records, $standIn] = $argv;
        require $root . '/vendor/autoload.php';
        if (function_exists('posix_setsid')) {
            // A task worker leads its own session, which is what Cancel ends.
            posix_setsid();
        }
        $config = new class extends App\Config\Config {
            public function __construct() {}

            public function settingString(string $key): string
            {
                return 'scan';
            }
        };
        $program = App\Core\Process\CommandLine::fromPrefix(App\Core\Process\PhpCliCommand::prefix())->with($standIn);
        $pool = Tests\Support\MediaInfo\MediaInfoReadPoolFactory::reading($config, new Tests\Support\Logging\SpyLogger(), $program);
        file_put_contents($records . '/scan.pid', (string) getmypid());
        $pool->run([['mediaFileId' => 1, 'filePath' => '/films/a.mkv', 'sourceSize' => 1, 'sourceMtime' => 1]], 1);
        PHP;

    /** Records its process id and hangs, as mediainfo does on a share that stopped answering. */
    private const string STAND_IN = <<<'PHP'
        <?php
        file_put_contents('__RECORDS__/read.pid', (string) getmypid());
        sleep(30);
        PHP;

    public function testAReadEndsWithTheProcessThatRunsTheScanWhenItsTaskIsCanceled(): void
    {
        $directory = $this->createTemporaryDirectory('read-cancel');
        $records = $directory . '/records';
        mkdir($records);
        file_put_contents($directory . '/scan.php', self::SCAN);
        file_put_contents($directory . '/stand-in.php', str_replace('__RECORDS__', addslashes($records), self::STAND_IN));
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

        $scan = proc_open(
            [...PhpCliCommand::prefix(), $directory . '/scan.php', dirname(__DIR__, 3), $records, $directory . '/stand-in.php'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($scan);

        try {
            $readPid = $this->waitForPid($records . '/read.pid');
            $scanPid = $this->waitForPid($records . '/scan.pid');
            self::assertTrue(ProcessUtils::isAlive($readPid), 'the read is running before the Cancel');

            $this->cancel($scanPid);

            self::assertTrue($this->endsWithin($readPid, 5.0), 'read ' . $readPid . ' outlived the Cancel of scan ' . $scanPid);
        } finally {
            proc_terminate($scan, 9);
            proc_close($scan);
        }
    }

    /** What Cancel does to a worker that leads its own session: TERM to its group, then KILL. */
    private function cancel(int $pid): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::assertTrue(WindowsProcessTree::terminate($pid));

            return;
        }
        if (!function_exists('posix_kill')) {
            self::markTestSkipped('Cancel signals a process group, which needs the posix extension.');
        }
        posix_kill(-$pid, 15);
        usleep(200000);
        posix_kill(-$pid, 9);
    }

    private function waitForPid(string $file): int
    {
        $deadline = microtime(true) + 20.0;
        while (microtime(true) < $deadline) {
            $pid = (int) @file_get_contents($file);
            if ($pid > 0) {
                return $pid;
            }
            usleep(20000);
        }
        self::fail('No process id appeared in ' . basename($file) . '.');
    }

    private function endsWithin(int $pid, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        while (ProcessUtils::isAlive($pid)) {
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(50000);
        }

        return true;
    }
}
