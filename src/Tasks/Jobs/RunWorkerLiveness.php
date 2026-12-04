<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\AwakeClock;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\Models\JobLifecycle;

/**
 * Whether a started run's worker may still be working, read from the row's `worker_pid` and
 * `worker_start_mark`, the reading its claim stored, or `updated_at` where none is. The
 * stale-run reaper and the bulk status override ask the same question, so an override never
 * rewrites a run the reaper would still leave alone.
 *
 * A worker whose pid runs with another start mark is gone. One whose mark cannot be confirmed
 * keeps its run only while the run writes to its row, for
 * {@see SettingsRegistry::UNCONFIRMED_WORKER_QUIET_SECONDS}, so a pid another program has
 * never holds a run for ever.
 */
final class RunWorkerLiveness
{
    /** The steady clock's reading by which a run claimed now has recorded its worker. */
    public static function startByFromNow(): int
    {
        return (int) ceil(AwakeClock::read()) + SettingsRegistry::ORPHANED_JOB_NO_PID_GRACE_SECONDS;
    }

    /**
     * The reading {@see startByFromNow()} stored on a run that has not started, or null. A started
     * run's `deadline_clock` is its time limit.
     *
     * @param array<string, mixed> $row
     */
    public static function startBy(?JobLifecycle $status, array $row): ?int
    {
        return $status === JobLifecycle::Starting ? RowCast::nullableInt($row['deadline_clock'] ?? null) : null;
    }

    /**
     * Whether a run with no recorded worker is still inside the grace a starting worker gets
     * to record itself. An unreadable `updated_at` counts as inside it.
     *
     * Either clock may say so, because the time of day can be set forward while a worker starts,
     * and a development server on Windows reads another steady clock than its workers. A reading
     * further off than the grace, or an `updated_at` still to come, is of neither.
     */
    public static function awaitingPid(string $updatedAt, int $now, ?int $startBy = null, ?float $clock = null): bool
    {
        $grace = SettingsRegistry::ORPHANED_JOB_NO_PID_GRACE_SECONDS;
        if ($startBy !== null) {
            $left = $startBy - ($clock ?? AwakeClock::read());
            if ($left > 0.0 && $left <= $grace + 1) {
                return true;
            }
        }
        $updatedAtTs = $updatedAt !== '' ? DbClock::parse($updatedAt) : null;

        return $updatedAtTs === null || (($startBy === null || $updatedAtTs <= $now) && ($now - $updatedAtTs) < $grace);
    }

    /** Whether the worker may be alive, as {@see verdict()} decides. */
    public static function mayBeAlive(ProcessIdentity $worker, string $updatedAt, int $now, ?int $startBy = null): bool
    {
        return self::verdict($worker, $updatedAt, $now, $startBy)->mayBeAlive();
    }

    /**
     * What the run's worker is: its recorded process as {@see ProcessIdentity::presence()} reads
     * it, or, with none recorded, whether it is still inside the grace a starting worker gets.
     *
     * A mark the cheap probes cannot read, as on macOS, is read again by starting a program
     * before a quiet run ends, and at once when `$bySpawning` asks for it.
     *
     * @param ?\Closure(ProcessIdentity, bool): ?ProcessPresence $presenceOf Reads the process table,
     *        given whether it may start a program. It gives null when it could not ask, as
     *        {@see \App\Core\Process\ProcessProbeTime} does once a page's check has no time left,
     *        and the run then stays for a later check.
     */
    public static function verdict(ProcessIdentity $worker, string $updatedAt, int $now, ?int $startBy = null, ?\Closure $presenceOf = null, bool $bySpawning = false): RunWorkerVerdict
    {
        if (!$worker->isSet()) {
            return self::awaitingPid($updatedAt, $now, $startBy) ? RunWorkerVerdict::MayBeAlive : RunWorkerVerdict::NeverRecorded;
        }
        // The update that brought the mark stopped that worker, whatever process has its pid now.
        if ($worker->startMark === ProcessIdentity::EARLIER_VERSION_MARK) {
            return RunWorkerVerdict::EndedByUpdate;
        }

        $presenceOf ??= static fn(ProcessIdentity $process, bool $spawning): ProcessPresence
            => $spawning ? $process->presenceBySpawning() : $process->presence();
        $presence = $presenceOf($worker, $bySpawning);
        $quiet = self::quietFor($updatedAt, $now) >= SettingsRegistry::UNCONFIRMED_WORKER_QUIET_SECONDS;
        if ($presence === ProcessPresence::Unconfirmed && $quiet && !$bySpawning) {
            $presence = $presenceOf($worker, true);
        }

        return match ($presence) {
            null                         => RunWorkerVerdict::MayBeAlive,
            ProcessPresence::Running     => RunWorkerVerdict::MayBeAlive,
            ProcessPresence::Gone        => RunWorkerVerdict::Gone,
            ProcessPresence::Unconfirmed => $quiet ? RunWorkerVerdict::UnconfirmedAndQuiet : RunWorkerVerdict::MayBeAlive,
        };
    }

    /** How long the row has gone unwritten, in seconds, and 0 for an unreadable `updated_at`. */
    private static function quietFor(string $updatedAt, int $now): int
    {
        $updatedAtTs = $updatedAt !== '' ? DbClock::parse($updatedAt) : null;

        return $updatedAtTs === null ? 0 : max(0, $now - $updatedAtTs);
    }
}
