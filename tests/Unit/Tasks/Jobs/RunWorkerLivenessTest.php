<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\DbClock;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Jobs\RunWorkerLiveness;
use App\Tasks\Jobs\RunWorkerVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\NoSuchProcess;

/** Pins the liveness question the stale-run reaper and the bulk status override share. */
final class RunWorkerLivenessTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    /**
     * A recorded worker counts only with its start mark, one that cannot be confirmed holds its
     * run only while the run writes, and a missing one waits out the grace from its last update.
     */
    #[DataProvider('cases')]
    public function testMayBeAlive(ProcessIdentity $worker, string $updatedAt, bool $alive): void
    {
        self::assertSame($alive, RunWorkerLiveness::mayBeAlive($worker, $updatedAt, self::NOW));
    }

    /** Each way a worker can be gone, or unconfirmed, gets its own verdict, so the sweep can say which. */
    #[DataProvider('verdicts')]
    public function testVerdict(ProcessPresence $presence, string $mark, int $quietSeconds, RunWorkerVerdict $expected): void
    {
        $asked = [];
        $verdict = RunWorkerLiveness::verdict(
            new ProcessIdentity(4242, $mark),
            DbClock::fromTimestamp(self::NOW - $quietSeconds),
            self::NOW,
            presenceOf: static function (ProcessIdentity $worker, bool $spawning) use ($presence, &$asked): ProcessPresence {
                $asked[] = $spawning;

                return $presence;
            },
        );

        self::assertSame($expected, $verdict);
        // A quiet unconfirmed worker is asked once more with every probe before its run ends.
        $quiet = $quietSeconds >= SettingsRegistry::UNCONFIRMED_WORKER_QUIET_SECONDS;
        self::assertSame($presence === ProcessPresence::Unconfirmed && $quiet && $mark !== ProcessIdentity::EARLIER_VERSION_MARK ? [false, true] : ($mark === ProcessIdentity::EARLIER_VERSION_MARK ? [] : [false]), $asked);
    }

    /** @return array<string, array{ProcessPresence, string, int, RunWorkerVerdict}> */
    public static function verdicts(): array
    {
        $bound = SettingsRegistry::UNCONFIRMED_WORKER_QUIET_SECONDS;

        return [
            'confirmed and quiet for a day'      => [ProcessPresence::Running, 'boot:1', 86400, RunWorkerVerdict::MayBeAlive],
            'pid given to another process'       => [ProcessPresence::Gone, 'boot:1', 0, RunWorkerVerdict::Gone],
            'unconfirmed, wrote just now'        => [ProcessPresence::Unconfirmed, 'boot:1', 0, RunWorkerVerdict::MayBeAlive],
            'unconfirmed, quiet below the bound' => [ProcessPresence::Unconfirmed, '', $bound - 1, RunWorkerVerdict::MayBeAlive],
            'unconfirmed, quiet for the bound'   => [ProcessPresence::Unconfirmed, '', $bound, RunWorkerVerdict::UnconfirmedAndQuiet],
            'worker of the earlier version'      => [ProcessPresence::Running, ProcessIdentity::EARLIER_VERSION_MARK, 0, RunWorkerVerdict::EndedByUpdate],
        ];
    }

    /** A worker that is starting keeps its grace when the time of day is set forward or back. */
    #[DataProvider('claims')]
    public function testAStartingRunWaitsOnTheSteadyClock(int $startByIn, int $updatedAgo, bool $awaiting): void
    {
        self::assertSame($awaiting, RunWorkerLiveness::awaitingPid(DbClock::fromTimestamp(self::NOW - $updatedAgo), self::NOW, 5000 + $startByIn, 5000.0));
    }

    /** @return array<string, array{int, int, bool}> */
    public static function claims(): array
    {
        $grace = SettingsRegistry::ORPHANED_JOB_NO_PID_GRACE_SECONDS;

        return [
            'claimed just now'                         => [$grace, 0, true],
            'claimed just now, clock set a year ahead' => [$grace, 365 * 86400, true],
            'grace over on both clocks'                => [0, $grace, false],
            'grace over, clock set a year back'        => [0, -365 * 86400, false],
            'claimed before the machine restarted'     => [90000, 90000, false],
            'another steady clock, time of day agrees' => [90000, 10, true],
        ];
    }

    /** Only a run that has not started reads its stored reading as the time to start by. */
    public function testAStartedRunsDeadlineIsNoStartingGrace(): void
    {
        self::assertSame(900, RunWorkerLiveness::startBy(JobLifecycle::Starting, ['deadline_clock' => 900]));
        self::assertNull(RunWorkerLiveness::startBy(JobLifecycle::Running, ['deadline_clock' => 900]));
        self::assertNull(RunWorkerLiveness::startBy(JobLifecycle::Starting, []));
    }

    /** @return array<string, array{ProcessIdentity, string, bool}> */
    public static function cases(): array
    {
        $grace = SettingsRegistry::ORPHANED_JOB_NO_PID_GRACE_SECONDS;
        $within = DbClock::fromTimestamp(self::NOW - $grace + 1);
        $past = DbClock::fromTimestamp(self::NOW - $grace);
        $own = ProcessIdentity::current();
        $justNow = DbClock::fromTimestamp(self::NOW);

        return [
            'own process, updated long ago'           => [$own, '2000-01-01 00:00:00', true],
            'own pid, another start, updated just now' => [new ProcessIdentity($own->pid, $own->startMark . '0'), $justNow, false],
            'own pid, no mark, updated just now'      => [new ProcessIdentity($own->pid, ''), $justNow, true],
            'own pid, no mark, updated long ago'      => [new ProcessIdentity($own->pid, ''), '2000-01-01 00:00:00', false],
            'own pid of the earlier version'          => [new ProcessIdentity($own->pid, ProcessIdentity::EARLIER_VERSION_MARK), $justNow, false],
            'dead pid, updated just now'              => [new ProcessIdentity(NoSuchProcess::PID, 'boot:1'), $within, false],
            'no pid inside the grace'                 => [ProcessIdentity::none(), $within, true],
            'no pid at the end of the grace'          => [ProcessIdentity::none(), $past, false],
            'no pid and an unreadable time'           => [ProcessIdentity::none(), 'invalid', true],
            'no pid and no time'                      => [ProcessIdentity::none(), '', true],
        ];
    }
}
