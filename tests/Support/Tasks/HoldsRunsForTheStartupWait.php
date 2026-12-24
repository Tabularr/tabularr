<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Background\RunnerStartupWait;
use App\Core\Models\Result;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\MockObject\Stub;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Builds the {@see AfterStartupLauncher} a duty of the background runner launches through, over a
 * stub task handler, with a startup wait the test steps through by setting how long ago the
 * runner first started. The wait has ended unless the test says otherwise, so a duty's own rules
 * read as they did before the wait.
 *
 * A launcher built again for the same test reads the same first start, as the successor of a
 * recycled runner does, so a test can recycle the runner between two ticks.
 */
trait HoldsRunsForTheStartupWait
{
    use CreatesTemporaryDirectories;

    /** How many seconds before now the runner first started. */
    private int $sinceRunnerStart = 3600;

    /** @var list<int|null> The wait each launch was given, in order, null for one that starts at once. */
    private array $startDelays = [];

    /** @var list<bool> Whether each launch carried the mark of a run the startup wait is for, which the recorded input leaves out. */
    private array $marked = [];

    private ?string $runnerStartFile = null;

    private const int RUNNER_FIRST_START = 1_800_000_000;

    /** The runner's first start on the monotonic clock. */
    private const float RUNNER_FIRST_START_CLOCK = 5_000.0;

    /** A launcher whose startup wait counts from the runner's first start of this test. */
    private function afterStartupLauncher(TaskHandler $handler): AfterStartupLauncher
    {
        if ($this->runnerStartFile === null) {
            $this->runnerStartFile = $this->createTemporaryDirectory('runner-start') . '/' . RunnerStartupWait::FILE_NAME;
            file_put_contents($this->runnerStartFile, json_encode(['launch' => 'test-launch', 'started_clock' => self::RUNNER_FIRST_START_CLOCK, 'started_at' => self::RUNNER_FIRST_START]));
        }
        $wait = new RunnerStartupWait(
            $this->runnerStartFile,
            'test-launch',
            fn(): int => self::RUNNER_FIRST_START + $this->sinceRunnerStart,
            new SettableMonotonicClock(self::RUNNER_FIRST_START_CLOCK + $this->sinceRunnerStart),
        );

        return new AfterStartupLauncher($wait, $handler);
    }

    /**
     * Records every launch of the stub handler through `$record`, and the wait each was given in
     * {@see $startDelays}, for launch() and launchDelayed() alike.
     *
     * @param \Closure(array<array-key, mixed>): Result<mixed> $record
     */
    private function recordLaunchesOf(TaskHandler&Stub $handler, \Closure $record): void
    {
        $handler->method('launch')->willReturnCallback(function (array $input) use ($record): Result {
            $this->startDelays[] = null;
            $this->marked[] = isset($input[TaskJob::STARTUP_WAIT_OPTION]);
            unset($input[TaskJob::STARTUP_WAIT_OPTION]);

            return $record($input);
        });
        $handler->method('launchDelayed')->willReturnCallback(function (array $input, int $delay) use ($record): Result {
            $this->startDelays[] = $delay;
            $this->marked[] = isset($input[TaskJob::STARTUP_WAIT_OPTION]);
            unset($input[TaskJob::STARTUP_WAIT_OPTION]);

            return $record($input);
        });
    }
}
