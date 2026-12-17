<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\ConnectionReach;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Library\Identity\ChangedRows;
use App\MediaServer\EpisodeOrders\OrderFollowUps;
use App\MediaServer\Sync\MediaServerOwedReadRunner;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\RunWait;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/**
 * Delegates pending media-server reads to their scoped runner, and reads again each series whose
 * new episode order a media server did not show yet when Set Episode Order set it.
 *
 * Such a series is read 5 and 15 minutes after its change, and 1 minute after it where Set Episode
 * Order stopped before its own reads, and a person who sets a few series
 * one after another leaves reads that fall due a minute or two apart. A run that has read the
 * series due now and still has one to read later waits in the queue through {@see RunWait} and
 * looks again as the same run when the next read falls due, so the task history keeps one row for
 * the whole wait rather than a row for each read. While it waits, the background duty starts no
 * other run of the task, so the run also looks again when the next titles fall due, if that comes
 * first, and reads them, and the duty wakes it sooner when a new change adds a read that falls due
 * before the run would look.
 */
#[ReadsConnections]
final class FinishMediaServerReadsSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly MediaServerOwedReadRunner $runner,
        private readonly ChangedRowsAnnouncer $announcer,
        private readonly OrderFollowUps $orderFollowUps,
        private readonly ConnectionReach $reach,
        private readonly RunWait $runWait,
        private readonly DateFormatterFactory $dateFormatters,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success();
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $changes = new ChangedRows();
        $notRead = $this->reach->notRead();
        $titles = $this->runner->run($changes, $notRead);
        $series = $this->orderFollowUps->run($changes);
        $this->announcer->announce($context->getJobId(), $changes);
        // The titles read are the run's count, which the results bar shows. The series whose new
        // episode order it read stay in the line, because they count another thing.
        $message = match (true) {
            $titles === 0 && $series === 0 && !$notRead->isEmpty() => 'No other media server had a title left to read.',
            $titles === 0 && $series === 0 => 'No media server had a title left to read.',
            $series === 0 => 'Finished the reads the media servers had left.',
            default => sprintf(
                'Finished the reads the media servers had left, and read %s whose new episode order a media server had not shown yet.',
                CountFormatter::withNoun($series, 'series', 'series'),
            ),
        };
        $read = $titles + $series > 0 || !$notRead->isEmpty();
        $message = trim($notRead->sentences('the next run asks it again', 'the next run asks them again') . ' ' . $message);
        $outcome = new SystemTaskOutcome($message, $read, count: SystemTaskCount::all($titles, 'title', 'titles', 'read'));
        $this->waitForTheNextSeries();

        return Result::successWithObject($outcome, $outcome->terminalMessage(), $read ? LogLevel::Verbose : LogLevel::Debug);
    }

    /**
     * Has the run wait in the queue until the next series whose new episode order a media server
     * has not shown yet falls due, or the next titles, when they fall due first. A run with no such
     * series left ends, and titles that fall due later start a run of their own.
     */
    private function waitForTheNextSeries(): void
    {
        $series = $this->orderFollowUps->firstDue();
        if ($series === null) {
            return;
        }
        $titles = $this->runner->nextStart();
        $at = max(time(), $titles === null ? $series : min($series, $titles));
        $this->runWait->waitUntil($at, self::waitLine($this->dateFormatters, $at));
    }

    /**
     * What the row of a run that waits says: that a media server does not show a series in its new
     * order yet, and when the run looks again, in the person's time format.
     */
    public static function waitLine(DateFormatterFactory $dateFormatters, int $at): string
    {
        $time = $dateFormatters->create()->dateAndTime($at)['time'] ?? date('H:i', $at);

        return 'A media server does not show a series in its new episode order yet, so this run looks again at ' . $time . '.';
    }
}
