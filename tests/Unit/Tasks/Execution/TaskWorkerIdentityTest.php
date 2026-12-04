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
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Support\StoppedRunEvent;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\BuildsStoppedRunLogs;

/**
 * Cancel and the time limit signal only the worker a run recorded. A process that has the pid
 * now and started at another time is another program, and one whose start cannot be confirmed
 * may be, so neither is ever signaled.
 */
final class TaskWorkerIdentityTest extends TestCase
{
    use BuildsStoppedRunLogs;

    /** @var resource|null */
    private $process = null;
    private int $pid = 0;

    protected function setUp(): void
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
        $this->process = $process;
        $this->pid = proc_get_status($process)['pid'];
        self::assertNotSame('', ProcessIdentity::of($this->pid)->startMark, 'this host reads start marks');
    }

    protected function tearDown(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
    }

    public function testOnlyTheRecordedProcessIsSignaled(): void
    {
        $service = $this->service(self::createStub(TaskJobRepository::class), self::createStub(TaskJobLifecycleRepository::class));
        $other = new ProcessIdentity($this->pid, 'boot:1');
        $unconfirmed = new ProcessIdentity($this->pid, '');

        self::assertTrue($service->terminateProcess($other), 'the recorded worker is gone');
        self::assertTrue(ProcessUtils::isAlive($this->pid), 'the process that has the pid now is left alone');
        self::assertFalse($service->terminateProcess($unconfirmed), 'an unconfirmed process is not signaled');
        self::assertTrue(ProcessUtils::isAlive($this->pid));
        self::assertTrue($service->terminateProcess(new ProcessIdentity($this->pid, ProcessIdentity::EARLIER_VERSION_MARK)));
        self::assertTrue(ProcessUtils::isAlive($this->pid), 'a run of the earlier version signals nothing');

        self::assertTrue($service->terminateProcess(ProcessIdentity::of($this->pid)));
        self::assertFalse(ProcessUtils::isAlive($this->pid), 'the recorded worker is stopped');
    }

    /**
     * Cancel on a run whose pid another process has ends the run as one whose worker is gone,
     * and leaves that process running.
     */
    public function testCancelEndsARunWhoseWorkerIsGoneWithoutSignalingThePid(): void
    {
        $finalized = [];
        [$service] = $this->cancelService('boot:1', $finalized);

        $result = $service->cancel(7);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('canceled', $result->getValue()['status']);
        self::assertFalse($result->getValue()['worker_alive']);
        self::assertTrue(ProcessUtils::isAlive($this->pid), 'Cancel never signals a process that is not the run\'s worker');
        self::assertCount(1, $finalized);
    }

    /** Cancel on a run whose worker cannot be confirmed asks it to stop and signals nothing. */
    public function testCancelLeavesAnUnconfirmedProcessAlone(): void
    {
        $finalized = [];
        [$service] = $this->cancelService('', $finalized);

        $result = $service->cancel(7);

        self::assertSame('cancel_requested', $result->getValue()['status']);
        self::assertTrue(ProcessUtils::isAlive($this->pid));
        self::assertSame([], $finalized, 'a second Cancel ends the run');
    }

    /**
     * @param list<string> $finalized
     * @return array{TaskLifecycleService}
     */
    private function cancelService(string $mark, array &$finalized): array
    {
        $job = TaskJob::fromRow(['id' => 7, 'task_key' => 'scan', 'status' => 'running', 'worker_pid' => $this->pid, 'worker_start_mark' => $mark, 'percent' => 40]);
        self::assertTrue($job->isSuccess());
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn($job);
        $lifecycle = self::createStub(TaskJobLifecycleRepository::class);
        $lifecycle->method('requestCancel')->willReturn(Result::successWithInt(1));
        $lifecycle->method('forceCancelFinalize')->willReturnCallback(static function (int $id, string $reason) use (&$finalized): Result {
            $finalized[] = $reason;

            return Result::successWithInt(1);
        });

        return [$this->service($jobs, $lifecycle)];
    }

    private function service(TaskJobRepository $jobs, TaskJobLifecycleRepository $lifecycle): TaskLifecycleService
    {
        $logger = new SpyLogger();
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishJobQueued')->willReturn(Result::success());

        return new TaskLifecycleService(
            self::createStub(TaskHandler::class),
            $jobs,
            $lifecycle,
            $publisher,
            new ResultHandler($logger),
            $logger,
            self::createStub(TaskFileHistoryRepository::class),
            new SessionMembers(),
            new TaskRegistry(),
            self::stoppedRunLog(),
            self::createStub(StoppedRunEvent::class),
            self::noProviderLaneStates(),
        );
    }
}
