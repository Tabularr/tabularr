<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\SettingsRegistry;
use App\Tasks\System\RescanAsks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\RescanHoldsFactory;

/** When a title was first held is kept while a run is there to look again, and for that title alone. */
final class MediaManagerRescanHoldRepositoryTest extends TestCase
{
    use AssertsResults;

    private const int NOW = 1_800_000_000;
    private const int HOUR = 3600;

    private RescanHoldsFactory $holds;

    protected function setUp(): void
    {
        $this->holds = new RescanHoldsFactory();
    }

    protected function tearDown(): void
    {
        $this->holds->db->close();
    }

    /**
     * The run that waits for a title is the oldest unfinished run that holds it with the same
     * asks, that no stop was asked of, and that the rescan at the limit did not answer. The run
     * that asks is left out.
     */
    public function testTheRunThatWaitsForATitleIsTheOldestUnfinishedOne(): void
    {
        $this->holds->job(4, 'queued');
        $this->holds->job(5, 'running');
        $this->holds->job(6, 'running', canceledByAPerson: true);
        $this->holds->job(7, 'completed');
        $this->holds->hold('/m/waits', self::NOW, 5);
        $this->holds->hold('/m/waits', self::NOW, 4);
        $this->holds->hold('/m/stopped', self::NOW, 6);
        $this->holds->hold('/m/ended', self::NOW, 7);
        $this->holds->hold('/m/both', self::NOW, 4, RescanAsks::Both);

        $waiting = fn(int $except = 0): array => self::assertSucceeded($this->holds->repository->waitingRuns(['/m/waits', '/m/stopped', '/m/ended', '/m/both', '/m/none'], RescanAsks::MediaManagers, $except));

        self::assertSame(['/m/waits' => 4], $waiting());
        self::assertSame(['/m/waits' => 5], $waiting(4));

        self::assertSucceeded($this->holds->repository->sending('/m/waits', RescanAsks::MediaManagers));
        self::assertSucceeded($this->holds->repository->answer('/m/waits', RescanAsks::MediaManagers));
        self::assertSame([], $waiting(), 'A rescan sent at the limit answers every run that waited.');
    }

    /**
     * What Tabularr asks by itself joins a person's waiting run, and a person's request never joins a run of
     * Tabularr's, because that one has Lidarr add no artist. A person's rescan answers both.
     */
    public function testAPersonsRequestNeverJoinsARunTabularrStarted(): void
    {
        $this->holds->job(4, 'queued');
        $this->holds->job(5, 'queued');
        $this->holds->hold('/m/own', self::NOW, 4, RescanAsks::MediaManagersByTabularr);
        $this->holds->hold('/m/person', self::NOW, 5, RescanAsks::MediaManagers);
        $waiting = fn(RescanAsks $asks): array => self::assertSucceeded($this->holds->repository->waitingRuns(['/m/own', '/m/person'], $asks));

        self::assertSame(['/m/own' => 4, '/m/person' => 5], $waiting(RescanAsks::MediaManagersByTabularr));
        self::assertSame(['/m/person' => 5], $waiting(RescanAsks::MediaManagers));

        $this->sent('/m/own', RescanAsks::MediaManagers);
        self::assertSame(['/m/person' => 5], $waiting(RescanAsks::MediaManagersByTabularr));
    }

    /** The run that held the title queues another, which holds it again hours later. */
    public function testARequeueKeepsWhenTheTitleWasFirstHeld(): void
    {
        $this->holds->job(1, 'running');
        self::assertSame(self::NOW, $this->holds->hold('/m/film', self::NOW, 1));
        $this->holds->job(2, 'queued');
        self::assertSucceeded($this->holds->repository->queued(['/m/film'], RescanAsks::MediaManagers, 2));
        $this->holds->job(1, 'completed');
        $this->holds->job(2, 'running');

        self::assertSame(self::NOW, $this->holds->hold('/m/film', self::NOW + 11 * self::HOUR, 2));
        self::assertSame(['/m/film' => 2], $this->holds->jobs());
    }

    /** A run another scan started holds the title while the first run's requeue still waits. */
    public function testAnotherRunHoldingTheTitleKeepsWhenItWasFirstHeld(): void
    {
        $this->holds->job(2, 'queued');
        $this->holds->hold('/m/film', self::NOW, 2);
        $this->holds->job(3, 'running');

        self::assertSame(self::NOW, $this->holds->hold('/m/film', self::NOW + self::HOUR, 3));
    }

    /** @return iterable<string, array{string, bool, int, bool}> */
    public static function endedRuns(): iterable
    {
        yield 'it finished without the title' => ['completed', false, 60, false];
        yield 'it finished with errors without the title' => ['completed_with_errors', false, 60, false];
        yield 'a person canceled it' => ['canceled', true, 60, false];
        yield 'the app stopped under it' => ['canceled', false, 11 * self::HOUR, true];
        yield 'it crashed' => ['failed', false, 11 * self::HOUR, true];
        yield 'the app stopped under it long ago' => ['canceled', false, 13 * self::HOUR, false];
        yield 'it crashed long ago' => ['failed', false, 13 * self::HOUR, false];
    }

    /**
     * A hold whose run ended without queueing another has ended, so a move that starts later is
     * counted from its own start. A run the app's stop or a crash ended says nothing about the
     * title, so its hold is kept for as long as a hold may last.
     */
    #[DataProvider('endedRuns')]
    public function testAHoldLastsAsLongAsItsRun(string $status, bool $canceledByAPerson, int $later, bool $kept): void
    {
        $this->holds->job(1, 'running');
        $this->holds->hold('/m/film', self::NOW, 1);
        $this->holds->job(1, $status, $canceledByAPerson);
        $this->holds->job(2, 'running');

        self::assertSame($kept ? self::NOW : self::NOW + $later, $this->holds->hold('/m/film', self::NOW + $later, 2));
    }

    /** A queue that stood still while the app was off keeps the count, however long that was. */
    public function testAHoldWhoseRunWaitsOutAStoppedAppKeepsItsTime(): void
    {
        $this->holds->job(1, 'queued');
        $this->holds->hold('/m/film', self::NOW, 1);

        $later = self::NOW + 2 * SettingsRegistry::MEDIAMANAGER_RESCAN_HOLD_LIMIT_SECONDS;
        self::assertSame(self::NOW, $this->holds->hold('/m/film', $later, 1));
    }

    /** A run removed from the history says no more than one that finished. */
    public function testAHoldWhoseRunIsGoneHasEnded(): void
    {
        $this->holds->hold('/m/film', self::NOW, 9);

        self::assertSame(self::NOW + 60, $this->holds->hold('/m/film', self::NOW + 60, 9));
    }

    /** A task run from the command line has no job, and holds every title it finds in use. */
    public function testARunWithNoJobKeepsEachTitleItHolds(): void
    {
        $this->holds->hold('/m/film', self::NOW);
        $this->holds->hold('/m/other', self::NOW + 60);

        self::assertSame(['/m/film' => 0, '/m/other' => 0], $this->holds->jobs());
    }

    /** Each title is counted from its own start, and ending one hold leaves the other. */
    public function testEachTitleIsCountedOnItsOwn(): void
    {
        $this->holds->job(1, 'running');
        $this->holds->hold('/m/film', self::NOW, 1);
        $this->holds->hold('/m/other', self::NOW + self::HOUR, 1);

        self::assertSame(
            ['/m/film' => self::NOW, '/m/other' => self::NOW + self::HOUR],
            self::assertSucceeded($this->holds->repository->heldSince(['/m/film', '/m/other', '/m/never'], RescanAsks::MediaManagers)),
        );

        self::assertSucceeded($this->holds->repository->end('/m/film'));
        self::assertSame(['/m/other' => 1], $this->holds->jobs());
        self::assertSame(self::NOW + 2 * self::HOUR, $this->holds->hold('/m/film', self::NOW + 2 * self::HOUR, 1));
    }

    /**
     * On the lab two runs waited for one title. The first sent its rescan at the limit, and the
     * second held the title again and started the loop over. The rescan answers each run that
     * waited, and a run queued after it holds the title from a new start.
     */
    public function testTheRescanSentAtTheLimitAnswersEveryRunThatWaited(): void
    {
        $this->holds->job(37, 'running');
        $this->holds->job(38, 'queued');
        $this->holds->hold('/m/film', self::NOW, 37);
        self::assertSucceeded($this->holds->repository->queued(['/m/film', '/m/never'], RescanAsks::MediaManagers, 38));
        $this->sent('/m/film');

        self::assertSame([], $this->holds->jobs());
        self::assertSame([], self::assertSucceeded($this->holds->repository->heldSince(['/m/film'], RescanAsks::MediaManagers)));
        self::assertSame(0, $this->holds->hold('/m/film', self::NOW + 60, 38));
        self::assertSame([], $this->holds->jobs());
        $this->holds->job(39, 'running');
        self::assertSame(self::NOW + 120, $this->holds->hold('/m/film', self::NOW + 120, 39));
        self::assertSame(0, $this->holds->hold('/m/film', self::NOW + 180, 38));
        self::assertSame(['/m/film' => 39], $this->holds->jobs());
    }

    /** A launch that folds into a run the rescan answered is new work, so that run has its rescan to send. */
    public function testALaunchFoldedIntoAnAnsweredRunIsNotAnswered(): void
    {
        $this->holds->job(12, 'queued');
        $this->holds->job(30, 'running');
        $this->holds->hold('/m/film', self::NOW, 30);
        self::assertSucceeded($this->holds->repository->queued(['/m/film'], RescanAsks::MediaManagers, 12));
        $this->sent('/m/film');
        self::assertSucceeded($this->holds->repository->queued(['/m/film'], RescanAsks::MediaManagers, 12));

        self::assertSame(self::NOW + 60, $this->holds->hold('/m/film', self::NOW + 60, 12));
    }

    /** A delete trigger folded into a waiting run while the rescan was being sent may report what that rescan missed. */
    public function testALaunchFoldedIntoAWaitingRunWhileTheRescanIsSentIsNotAnswered(): void
    {
        $this->holds->job(12, 'queued');
        $this->holds->job(30, 'running');
        $this->holds->hold('/m/film', self::NOW, 30);
        self::assertSucceeded($this->holds->repository->queued(['/m/film'], RescanAsks::MediaManagers, 12));
        self::assertSucceeded($this->holds->repository->sending('/m/film', RescanAsks::MediaManagers));
        self::assertSucceeded($this->holds->repository->queued(['/m/film'], RescanAsks::MediaManagers, 12));
        self::assertSucceeded($this->holds->repository->answer('/m/film', RescanAsks::MediaManagers));

        self::assertSame(self::NOW + 60, $this->holds->hold('/m/film', self::NOW + 60, 12));
    }

    /** A rescan the media manager did not take answers no run, and the count goes on. */
    public function testARescanThatWasNotSentAnswersNoRun(): void
    {
        $this->holds->job(12, 'queued');
        $this->holds->hold('/m/film', self::NOW, 12);
        self::assertSucceeded($this->holds->repository->sending('/m/film', RescanAsks::MediaManagers));
        self::assertSucceeded($this->holds->repository->notSent('/m/film', RescanAsks::MediaManagers));

        self::assertSame(self::NOW, $this->holds->hold('/m/film', self::NOW + 60, 12));
    }

    /** A person cancels one of two runs that wait for a title, and the other keeps the count. */
    public function testCancelingOneOfTwoWaitingRunsKeepsTheCount(): void
    {
        $this->holds->job(12, 'queued');
        $this->holds->job(20, 'running');
        $this->holds->hold('/m/film', self::NOW, 12);
        $this->holds->hold('/m/film', self::NOW + 60, 20);
        $this->holds->job(20, 'canceled', true);

        self::assertSame(self::NOW, $this->holds->hold('/m/film', self::NOW + self::HOUR, 12));
    }

    /** A database restored from a backup gives a job's id out again, and the new job is neither answered nor held. */
    public function testAJobThatTookAnIdAfterARestoreIsAnotherRun(): void
    {
        $this->holds->job(12, 'queued');
        $this->holds->hold('/m/film', self::NOW, 12);
        $this->sent('/m/film');
        $this->holds->hold('/m/other', self::NOW, 12);
        $this->holds->job(12, 'running', createdAt: \App\Core\Utils\DbClock::fromTimestamp(self::NOW + 60));

        self::assertSame(self::NOW + 120, $this->holds->hold('/m/film', self::NOW + 120, 12));
        self::assertSame(self::NOW + 120, $this->holds->hold('/m/other', self::NOW + 120, 12));
    }

    /** A rescan that asked both kinds sent what a run that asks the media managers alone waits to send. */
    public function testARescanThatAskedBothAnswersTheRunsThatAskOne(): void
    {
        $this->holds->job(7, 'queued');
        $this->holds->job(8, 'running');
        $this->holds->hold('/m/film', self::NOW, 7);
        $this->holds->hold('/m/film', self::NOW, 8, RescanAsks::Both);
        $this->sent('/m/film', RescanAsks::Both);

        self::assertSame(0, $this->holds->hold('/m/film', self::NOW + 60, 7));
    }

    /**
     * A run that asked the media servers alone sent their scans at its limit. The run that asks
     * the media manager keeps its own count, and a title that settled ends both.
     */
    public function testARescanAnswersNoRunThatAsksOtherConnections(): void
    {
        $this->holds->job(7, 'queued');
        $this->holds->job(8, 'running');
        $this->holds->hold('/m/film', self::NOW, 7);
        $this->holds->hold('/m/film', self::NOW + 60, 8, RescanAsks::MediaServers);
        $this->sent('/m/film', RescanAsks::MediaServers);

        self::assertSame(['/m/film' => self::NOW], self::assertSucceeded($this->holds->repository->heldSince(['/m/film'], RescanAsks::MediaManagers)));
        self::assertSame([], self::assertSucceeded($this->holds->repository->heldSince(['/m/film'], RescanAsks::MediaServers)));
        self::assertSame(self::NOW, $this->holds->hold('/m/film', self::NOW + self::HOUR, 7));

        self::assertSucceeded($this->holds->repository->end('/m/film'));
        self::assertSame(0, $this->holds->db->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_rescan_holds'));
    }

    /** The row of a title whose rescan was sent goes once the runs it answered have ended. */
    public function testAnAnsweredRowGoesWithTheRunsItAnswered(): void
    {
        $this->holds->job(37, 'running');
        $this->holds->hold('/m/film', self::NOW, 37);
        $this->sent('/m/film');
        $this->holds->job(40, 'running');
        $this->holds->hold('/m/other', self::NOW + 60, 40);
        self::assertSame(2, $this->holds->db->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_rescan_holds'));
        $this->holds->job(37, 'completed');
        $this->holds->hold('/m/other', self::NOW + 120, 40);

        self::assertSame(1, $this->holds->db->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_rescan_holds'));
    }

    /** Nearly every title a run rescans was never held, and ending no hold writes nothing. */
    public function testEndingAHoldThatIsNotThereWritesNothing(): void
    {
        $this->holds->job(1, 'running');
        $this->holds->hold('/m/film', self::NOW, 1);
        self::assertTrue($this->holds->db->exec('PRAGMA query_only = 1'));

        self::assertSucceeded($this->holds->repository->end('/m/settled'));
    }

    private function sent(string $titlePath, RescanAsks $asks = RescanAsks::MediaManagers): void
    {
        self::assertSucceeded($this->holds->repository->sending($titlePath, $asks));
        self::assertSucceeded($this->holds->repository->answer($titlePath, $asks));
    }
}
