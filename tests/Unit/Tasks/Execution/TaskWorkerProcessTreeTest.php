<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\PhpCliCommand;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\SessionMembers;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\Parallel\ProviderLaneStateRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\BuildsStoppedRunLogs;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Stopping an isolated worker also stops the process it started. */
final class TaskWorkerProcessTreeTest extends TestCase
{
    use BuildsStoppedRunLogs;
    use CreatesTemporaryDirectories;

    public function testStopsWorkerAndChildOnTheCurrentPlatform(): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && !function_exists('posix_setsid')) {
            self::markTestSkipped('POSIX process groups require the posix extension.');
        }
        $root = $this->createTemporaryDirectory('worker-tree');
        $marker = $root . '/child.pid';
        $script = $root . '/worker.php';
        $childCommand = CommandLine::fromPrefix(PhpCliCommand::prefix())->with('-r', 'sleep(60);')->argv();
        $code = '<?php if (function_exists("posix_setsid")) { posix_setsid(); } '
            . '$process = proc_open(' . var_export($childCommand, true) . ', '
            . var_export([0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
                1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
                2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], true)
            . ', $pipes, null, null, ["bypass_shell" => true]); '
            . 'file_put_contents(' . var_export($marker, true) . ', proc_get_status($process)["pid"] . "\n"); sleep(60);';
        self::assertNotFalse(file_put_contents($script, $code));
        $process = proc_open(
            CommandLine::fromPrefix(PhpCliCommand::prefix())->with($script)->argv(),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($process);
        $pid = proc_get_status($process)['pid'];
        $logger = new SpyLogger();
        $service = new TaskLifecycleService(
            self::createStub(TaskHandler::class),
            self::createStub(TaskJobRepository::class),
            self::createStub(TaskJobLifecycleRepository::class),
            self::createStub(MercurePublisher::class),
            new ResultHandler($logger),
            $logger,
            self::createStub(TaskFileHistoryRepository::class),
            new SessionMembers(),
            new TaskRegistry(),
            self::stoppedRunLog(),
            self::createStub(StoppedRunEvent::class),
            self::noProviderLaneStates(),
        );
        $childPid = 0;
        try {
            // The file exists before the pid is written into it, so the wait is for the
            // newline that ends the pid.
            $until = hrtime(true) + 10_000_000_000;
            while (!str_ends_with((string) @file_get_contents($marker), "\n") && hrtime(true) < $until) {
                usleep(10_000);
            }
            self::assertFileExists($marker);
            $childPid = (int) trim((string) file_get_contents($marker));
            self::assertGreaterThan(0, $childPid);
            self::assertTrue(ProcessUtils::isAlive($pid));
            self::assertTrue(ProcessUtils::isAlive($childPid));
            self::assertTrue($service->terminateProcess(ProcessIdentity::of($pid)));
            self::assertFalse(ProcessUtils::isAlive($pid));
            self::assertFalse(ProcessUtils::isAlive($childPid));
        } finally {
            if (ProcessUtils::isAlive($pid)) {
                $service->terminateProcess(ProcessIdentity::of($pid));
            }
            if ($childPid > 0 && ProcessUtils::isAlive($childPid)) {
                $service->terminateProcess(ProcessIdentity::of($childPid));
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
    }

    /**
     * A scan's worker that is ended runs no cleanup of its own, so the stop deletes the saved
     * rounds of the scans whose process is gone once the worker is. Cancel and a run's time
     * limit both end a worker this way.
     */
    public function testEndingAWorkerForgetsTheLaneStatesOfEndedScans(): void
    {
        $process = proc_open(
            CommandLine::fromPrefix(PhpCliCommand::prefix())->with('-r', 'sleep(60);')->argv(),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($process);
        $pid = proc_get_status($process)['pid'];
        $logger = new SpyLogger();
        $laneStates = $this->createMock(ProviderLaneStateRepository::class);
        $laneStates->expects($this->once())->method('forgetRunsOfEndedScans')->with('')->willReturn(Result::successWithInt(2));
        $service = new TaskLifecycleService(
            self::createStub(TaskHandler::class),
            self::createStub(TaskJobRepository::class),
            self::createStub(TaskJobLifecycleRepository::class),
            self::createStub(MercurePublisher::class),
            new ResultHandler($logger),
            $logger,
            self::createStub(TaskFileHistoryRepository::class),
            new SessionMembers(),
            new TaskRegistry(),
            self::stoppedRunLog(),
            self::createStub(StoppedRunEvent::class),
            $laneStates,
        );
        try {
            self::assertTrue($service->terminateProcess(ProcessIdentity::of($pid)));
            self::assertFalse(ProcessUtils::isAlive($pid));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
    }

    /**
     * GNU `timeout` puts itself and its command in a process group of their own, as the
     * MediaInfo read does, so a signal to the worker's group misses them. Stop ends them
     * through the worker's session.
     */
    public function testStopsAChildThatLeadsItsOwnProcessGroup(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_setsid') || !is_dir('/proc/self')) {
            self::markTestSkipped('The worker session is read from /proc on Linux.');
        }
        $root = $this->createTemporaryDirectory('worker-session');
        $marker = $root . '/timeout.pid';
        $script = $root . '/worker.php';
        $pipeline = 'timeout 60 sh -c ' . escapeshellarg('timeout 50 sleep 55 & echo $! > ' . escapeshellarg($marker) . '; wait');
        $code = '<?php posix_setsid(); exec(' . var_export($pipeline, true) . '); sleep(60);';
        self::assertNotFalse(file_put_contents($script, $code));
        $process = proc_open(
            CommandLine::fromPrefix(PhpCliCommand::prefix())->with($script)->argv(),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($process);
        $pid = proc_get_status($process)['pid'];
        $logger = new SpyLogger();
        $service = new TaskLifecycleService(
            self::createStub(TaskHandler::class),
            self::createStub(TaskJobRepository::class),
            self::createStub(TaskJobLifecycleRepository::class),
            self::createStub(MercurePublisher::class),
            new ResultHandler($logger),
            $logger,
            self::createStub(TaskFileHistoryRepository::class),
            new SessionMembers(),
            new TaskRegistry(),
            self::stoppedRunLog(),
            self::createStub(StoppedRunEvent::class),
            self::noProviderLaneStates(),
        );
        $timeoutPid = 0;
        try {
            $until = hrtime(true) + 5_000_000_000;
            while (trim((string) @file_get_contents($marker)) === '' && hrtime(true) < $until) {
                usleep(10_000);
            }
            $timeoutPid = (int) trim((string) file_get_contents($marker));
            self::assertGreaterThan(0, $timeoutPid);
            // The shell writes the number as it starts timeout, which makes its own group a moment later.
            while (posix_getpgid($timeoutPid) !== $timeoutPid && hrtime(true) < $until) {
                usleep(10_000);
            }
            self::assertSame($timeoutPid, posix_getpgid($timeoutPid), 'timeout leads its own process group');
            self::assertNotSame(posix_getpgid($pid), posix_getpgid($timeoutPid));

            self::assertTrue($service->terminateProcess(ProcessIdentity::of($pid)));

            $until = hrtime(true) + 2_000_000_000;
            while (ProcessUtils::isAlive($timeoutPid) && hrtime(true) < $until) {
                usleep(20_000);
            }
            self::assertFalse(ProcessUtils::isAlive($timeoutPid), 'the timeout in its own group is gone');
        } finally {
            if ($timeoutPid > 0 && ProcessUtils::isAlive($timeoutPid)) {
                posix_kill($timeoutPid, 9);
            }
            if (ProcessUtils::isAlive($pid)) {
                posix_kill($pid, 9);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
    }
}
