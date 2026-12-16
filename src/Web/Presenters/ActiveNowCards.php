<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\DbClock;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Jobs\StartTimeWait;
use App\Tasks\Jobs\TaskJob;

/**
 * The cards of the Task Dashboard's Active Now section: which runs have one, which of those
 * show, in which order, and when that changes next.
 *
 * A run's card shows once the run has existed for {@see self::SHOW_AFTER_SECONDS}, so a run that
 * ends sooner never shows one, and a run that showed a card keeps it for
 * {@see self::LEAVE_AFTER_SECONDS} after it ends, with its last status. Without the two waits a
 * burst of short runs added and removed a card several times a second, and the history under
 * the cards jumped up and down with each one. A card not shown yet is still drawn, hidden, so
 * the live updates keep it current and a run's events never ask for a card it already has.
 *
 * A run that waits for a start time set on it, as {@see StartTimeWait} decides, is not supposed
 * to run yet, so its card shows only when that time comes and Active Now does not count it until
 * then. A schedule that runs at midnight would otherwise sit in Active Now all day. A run that
 * waits only for a concurrency limit, a conflicting task, or another run has no such time, so
 * its card shows as any other run's does.
 *
 * The cards go oldest first, so they stay packed to the left: the run that has existed longest has
 * the first place, a new run's card is added at the end, and when a card leaves, the cards after it
 * move left. A run whose creation time cannot be read shows its card at once rather than never.
 * Turned off, Active Now has no card at all, and the history, its Active filter, and the top bar's
 * count still count every run.
 */
final readonly class ActiveNowCards
{
    /**
     * How long a run exists before its card shows. Library Stats runs launched half a second
     * apart each ended within two seconds of being queued. The times a run stores and the time
     * the page reads are whole seconds, so a run created late in one second and read early in a
     * later one looks almost a second older than it is, and a card that waits two seconds shows
     * for a run that has existed for at least one.
     */
    public const int SHOW_AFTER_SECONDS = 2;

    /** How long a card stays after its run ends, long enough to read how it ended. */
    public const int LEAVE_AFTER_SECONDS = 3;

    /**
     * @param list<array{job: TaskJob, shown: bool, waitsForStart: bool}> $cards Oldest run first.
     * @param int $nextChangeMs How long until a card shows or leaves, or 0 when none will.
     */
    private function __construct(
        public bool $on,
        public array $cards,
        public int $nextChangeMs,
    ) {}

    /**
     * The stored time from which a run that ended still has its card, which the query of the runs
     * that ended reads from.
     *
     * @param int $now The time, as a Unix timestamp.
     */
    public static function endedSince(int $now): string
    {
        return DbClock::fromTimestamp($now - self::LEAVE_AFTER_SECONDS);
    }

    /**
     * @param list<TaskJob> $activeJobs Every run that has not ended.
     * @param list<TaskJob> $endedJobs The runs that ended in the last {@see self::LEAVE_AFTER_SECONDS}.
     * @param int $now The time, as a Unix timestamp.
     */
    public static function of(array $activeJobs, array $endedJobs, int $now, bool $on = true): self
    {
        if (!$on) {
            return new self(false, [], 0);
        }
        $cards = [];
        $changes = [];
        foreach ($activeJobs as $job) {
            $created = DbClock::parse($job->createdAt);
            $showsAt = $created === null ? $now : $created + self::SHOW_AFTER_SECONDS;
            $startsAt = StartTimeWait::startsAt($job, $now);
            if ($startsAt !== null) {
                $showsAt = max($showsAt, $startsAt);
            }
            $shown = $showsAt <= $now;
            if (!$shown) {
                $changes[] = $showsAt - $now;
            }
            $cards[$job->id] = ['job' => $job, 'shown' => $shown, 'waitsForStart' => $startsAt !== null];
        }
        foreach ($endedJobs as $job) {
            if (isset($cards[$job->id]) || JobLifecycle::isUnfinishedStatus($job->status)) {
                continue;
            }
            $created = DbClock::parse($job->createdAt);
            $ended = DbClock::parse($job->finishedAt ?? '');
            if ($created === null || $ended === null || $ended - $created < self::SHOW_AFTER_SECONDS) {
                continue;
            }
            $leavesAt = $ended + self::LEAVE_AFTER_SECONDS;
            if ($leavesAt <= $now) {
                continue;
            }
            $changes[] = $leavesAt - $now;
            $cards[$job->id] = ['job' => $job, 'shown' => true, 'waitsForStart' => false];
        }
        ksort($cards);

        return new self(true, array_values($cards), $changes === [] ? 0 : min($changes) * 1000);
    }

    /** How many shown cards are of runs that have not ended, which the count beside the heading says. */
    public function shownUnfinished(): int
    {
        $count = 0;
        foreach ($this->cards as $card) {
            if ($card['shown'] && JobLifecycle::isUnfinishedStatus($card['job']->status)) {
                $count++;
            }
        }

        return $count;
    }

    /** Whether any card shows, which decides whether the heading does. */
    public function anyShown(): bool
    {
        foreach ($this->cards as $card) {
            if ($card['shown']) {
                return true;
            }
        }

        return false;
    }
}
