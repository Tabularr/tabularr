<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Files\PathAnswer;
use App\Core\Files\PathAnswerPoller;
use App\Core\Files\PathAnswerWait;
use App\Core\Files\PathSilences;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LogClock;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogRecord;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TaskProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Support\TaskWaitFolders;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Logging\TaskLogRepository;
use Override;

/**
 * Puts "Waiting for <folder> to answer" on a running task whose worker waits on a share that
 * stopped answering after the task started, because that worker cannot write it.
 *
 * A worker whose share goes silent waits in a kernel call, or behind a child that does, and
 * writes nothing to its row. This duty runs in the background runner and calls a job waiting
 * when two things hold for {@see SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS}: the worker
 * has written nothing, and a folder it works in, as {@see TaskWaitFolders::forJob()} names
 * them, has not answered an open from a child of its {@see PathAnswerPoller}. A slow
 * file on a share that answers leaves its folder answering at once, so a slow task is never
 * called waiting.
 *
 * The line goes on the row only while the worker stays quiet, and becomes "Every folder
 * answered. The task goes on." when the folder answers before the worker writes again. The
 * worker's next write replaces either. The notice that a task waits, and the one that its
 * folder answers, also go into the task's own log through
 * {@see TaskLogRepository::appendRunnerLine()}, which the worker's flush keeps. The poller is this duty's own, so its questions never
 * meet the watcher's. Stop is not touched, because it ends the worker's session.
 */
final class TaskStallDuty implements BackgroundDuty
{
    /** How often a pass runs, in seconds, which is the patience a folder gets. */
    private const int TICK_SECONDS = 3;

    /** How long a pass waits for the questions it opens, so a folder that answers is heard in the same pass. */
    private const float NEW_QUESTION_WAIT_SECONDS = 0.25;


    public const string ANSWERED_LINE = 'Every folder answered. The task goes on.';

    private ?float $lastTick = null;

    /** @var array<int, array{folder: string, line: string, seen: string}> The line this duty last put on each quiet job, and the worker's last write it saw. */
    private array $waiting = [];

    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly TaskJobLifecycleRepository $lifecycle,
        private readonly TaskWaitFolders $waitFolders,
        private readonly PathAnswerPoller $poller,
        private readonly MercurePublisher $publisher,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
        private readonly LoggerInterface $logger,
        private readonly TaskLogRepository $taskLogs,
        private readonly LogClock $logClock,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'task-stalls';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(self::TICK_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();

        $before = DbClock::fromTimestamp(time() - (int) ceil(SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS));
        $quiet = $this->jobs->quietRunningJobs($before)->log($this->handler, __METHOD__);
        if ($quiet->isFailure()) {
            return $quiet;
        }

        $asked = [];
        $folders = [];
        foreach ($quiet->getValue() as $job) {
            $jobFolders = $this->waitFolders->forJob($job);
            if ($jobFolders === []) {
                continue;
            }
            $asked[$job->id] = [$job, $jobFolders];
            foreach ($jobFolders as $folder) {
                $folders[$folder] = true;
            }
        }

        // Asked even with no folder, so a question a finished job left open is reaped once it answers.
        $silences = $this->poller->silentPaths(array_map('strval', array_keys($folders)), self::NEW_QUESTION_WAIT_SECONDS);
        foreach ($asked as [$job, $jobFolders]) {
            $this->report($job, $jobFolders, $silences);
        }
        $this->waiting = array_intersect_key($this->waiting, $asked);

        return Result::success();
    }

    #[Override]
    public function shutdown(): void
    {
        $this->poller->close();
    }

    /**
     * Puts the waiting line on one quiet job, or the answered line once its folder answers. A
     * folder whose child did not start has not answered, so its line stays as it was.
     *
     * @param list<string> $folders
     */
    private function report(TaskJob $job, array $folders, PathSilences $silences): void
    {
        $silent = $silences->silent;
        $known = $this->waiting[$job->id] ?? null;
        foreach ($folders as $folder) {
            if (($silent[$folder] ?? 0.0) < SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS) {
                continue;
            }
            $line = PathAnswerWait::waitingMessage($folder, $silent[$folder]);
            if ($known !== null && $known['line'] === $line && $known['seen'] === $job->updatedAt) {
                return;
            }
            if (!$this->writeLine($job, $line)) {
                unset($this->waiting[$job->id]);
                return;
            }
            if ($known === null || $known['folder'] !== $folder) {
                $this->notice($job->id, sprintf(
                    'Task #%d, %s, is waiting for %s to answer. It has been silent for %s, and the task goes on when it answers.%s',
                    $job->id,
                    $this->taskRegistry->get($job->taskKey)?->getLabel() ?? $job->taskKey,
                    $folder,
                    DurationFormatter::words((int) $silent[$folder]),
                    PathAnswerWait::promptSuffix($folder),
                ));
            }
            $this->waiting[$job->id] = ['folder' => $folder, 'line' => $line, 'seen' => $job->updatedAt];

            return;
        }

        // A folder still being asked has not answered yet, however short its silence is so far.
        if ($known === null || $silences->answerOf($known['folder']) !== PathAnswer::Answered) {
            return;
        }
        $this->writeLine($job, self::ANSWERED_LINE);
        $this->notice($job->id, sprintf('%s answers again, so task #%d goes on.', $known['folder'], $job->id));
        unset($this->waiting[$job->id]);
    }

    /** Logs a notice in `app.log` and in the task's own log, where its worker cannot write it. */
    private function notice(int $jobId, string $message): void
    {
        $this->logger->notice($message, LogChannel::TASK_STALL);
        $pid = getmypid();
        $this->taskLogs->appendRunnerLine($jobId, (new LogRecord(
            LogLevel::Notice,
            LogText::printable($message),
            $this->logClock->nowFormatted(),
            pid: $pid === false ? 0 : $pid,
            category: LogChannel::TASK_STALL,
        ))->toLine());
    }

    /** Writes a line the worker has not overtaken, and returns whether it went on the row. */
    private function writeLine(TaskJob $job, string $line): bool
    {
        $written = $this->lifecycle->updateQuietLine($job->id, $job->updatedAt, $line)->log($this->handler, __METHOD__);
        if ($written->isFailure() || $written->getValue() === 0) {
            return false;
        }
        $this->publisher->publishTaskEvent(
            $job->id,
            TaskProgressEvent::make($job->id, $job->status, $job->percent, $line, null, $job->taskKey),
        )->log($this->handler, __METHOD__);

        return true;
    }
}
