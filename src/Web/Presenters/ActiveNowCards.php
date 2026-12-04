<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\DbClock;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Jobs\TaskJob;

/**
 * The cards of the Task Dashboard's Active Now section: which runs have one, which of those
 * show, and when that changes next.
 *
 * A run's card shows once the run has existed for {@see self::SHOW_AFTER_SECONDS}, so a run that
 * ends sooner never shows one, and a run that showed a card keeps it for
 * {@see self::LEAVE_AFTER_SECONDS} after it ends, with its last status. Without the two waits a
 * burst of short runs added and removed a card several times a second, and the history under
 * the cards jumped up and down with each one. A card not shown yet is still drawn, hidden, so
 * the live updates keep it current and a run's events never ask for a card it already has.
 *
 * Every card keeps its place, newest run first, so a run that ends moves no other card. A run
 * whose creation time cannot be read shows its card at once rather than never. Turned off,
 * Active Now has no card at all, and the history, its Active filter, and the top bar's count
 * still count every run.
 */
final readonly class ActiveNowCards
{
    /**
     * How long a run exists before its card shows. Library Stats runs launched half a second
     * apart each ended within two seconds of being queued, and the times a run stores are whole
     * seconds, so five leaves room for a slower machine.
     */
    public const int SHOW_AFTER_SECONDS = 5;

    /**
     * How long a card stays after its run ends, long enough to read how it ended, and long
     * enough that the next run of a burst takes its place before the section closes.
     */
    public const int LEAVE_AFTER_SECONDS = 10;

    /**
     * @param list<array{job: TaskJob, shown: bool}> $cards Newest run first.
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
            $shown = $showsAt <= $now;
            if (!$shown) {
                $changes[] = $showsAt - $now;
            }
            $cards[$job->id] = ['job' => $job, 'shown' => $shown];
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
            $cards[$job->id] = ['job' => $job, 'shown' => true];
        }
        krsort($cards);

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
