<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\OrderFollowUpRepository;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MediaServer\Sync\MediaServerFollowUpPlan;
use App\MediaServer\Sync\MediaServerOwedReads;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\FinishMediaServerReadsDuty;
use App\Tasks\System\FinishMediaServerReadsSystemTask;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\HoldsRunsForTheStartupWait;
use Tests\Support\Tasks\TaskKeys;

/** The follow-up task is launched when its reads fall due and never queued ahead of them. */
final class FinishMediaServerReadsDutyTest extends TestCase
{
    use AssertsResults;
    use HoldsRunsForTheStartupWait;

    private MediaServerOwedReads&MockObject $pending;
    private TaskHandler&MockObject $handler;
    private TaskJobRepository&MockObject $jobs;
    private SettableMonotonicClock $clock;
    private ?OrderFollowUpRepository $orderFollowUps = null;
    private bool $aReadWaits = true;

    protected function setUp(): void
    {
        $this->pending = $this->createMock(MediaServerOwedReads::class);
        $this->handler = $this->createMock(TaskHandler::class);
        $this->jobs = $this->createMock(TaskJobRepository::class);
        $this->clock = new SettableMonotonicClock();
    }

    public function testADueBatchLaunchesTheTaskWithItsTitlesAndSummary(): void
    {
        $this->pending->expects(self::once())->method('nextFollowUp')->willReturn(new MediaServerFollowUpPlan(['/m/One', '/m/Two'], 'Jellyfin: 2 files in 2 titles (One). Read 1 of 3.', time() - 1));
        $this->jobs->expects(self::once())->method('countActiveByTaskKey')
            ->with(TaskKeys::of(FinishMediaServerReadsSystemTask::class))->willReturn(Result::successWithInt(0));
        $this->handler->expects(self::once())->method('launch')->with([
            'task_key'       => TaskKeys::of(FinishMediaServerReadsSystemTask::class),
            'target_paths'   => ['/m/One', '/m/Two'],
            'trigger_source' => 'auto',
            'target_summary' => 'Jellyfin: 2 files in 2 titles (One). Read 1 of 3.',
            'startup_wait'   => true,
        ])->willReturn(Result::successWithArray(['job_id' => 7, 'status' => 'starting']));
        $this->handler->expects(self::never())->method('launchDelayed');

        self::assertTrue($this->duty()->tick()->isSuccess());
    }

    /**
     * OWNER-SET-ORDER-NO-WAIT: a series whose new episode order a media server had not shown yet when
     * Set Episode Order set it is read again by the same task once its read falls due, while no file waits.
     */
    public function testADueOrderFollowUpLaunchesTheTaskWithoutFiles(): void
    {
        $followUps = self::createStub(OrderFollowUpRepository::class);
        $followUps->method('firstDue')->willReturn(Result::successWithString(DbClock::fromTimestamp(time() - 1)));
        $this->orderFollowUps = $followUps;
        $this->pending->expects(self::once())->method('nextFollowUp')->willReturn(null);
        $this->jobs->expects(self::once())->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->handler->expects(self::once())->method('launch')->with([
            'task_key'       => TaskKeys::of(FinishMediaServerReadsSystemTask::class),
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'target_summary' => 'Series whose new episode order a media server has not shown yet.',
        ])->willReturn(Result::successWithArray(['job_id' => 7, 'status' => 'starting']));

        self::assertTrue($this->duty()->tick()->isSuccess());
    }

    public function testAnOrderFollowUpNotDueYetCreatesNoJob(): void
    {
        $followUps = self::createStub(OrderFollowUpRepository::class);
        $followUps->method('firstDue')->willReturn(Result::successWithString(DbClock::fromTimestamp(time() + 45)));
        $this->orderFollowUps = $followUps;
        $this->pending->expects(self::once())->method('nextFollowUp')->willReturn(null);
        $this->jobs->expects(self::once())->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->handler->expects(self::never())->method('launch');

        self::assertTrue($this->duty()->tick()->isNoOp());
    }

    public function testABatchNotDueYetCreatesNoJob(): void
    {
        $this->pending->expects(self::once())->method('nextFollowUp')->willReturn(new MediaServerFollowUpPlan(['/m/One'], 'Plex: 1 file in 1 title (One). Read 1 of 3.', time() + 45));
        $this->jobs->expects(self::once())->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->handler->expects(self::never())->method('launch');
        $this->handler->expects(self::never())->method('launchDelayed');

        self::assertTrue($this->duty()->tick()->isNoOp());
    }

    public function testNothingWaitingCreatesNoJob(): void
    {
        $this->pending->expects(self::once())->method('nextFollowUp')->willReturn(null);
        $this->jobs->expects(self::once())->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->handler->expects(self::never())->method('launch');

        self::assertTrue($this->duty()->tick()->isNoOp());
    }

    /** While no file waits for a read, no plan is asked for, because planning takes the whole media server sync. */
    public function testNoWaitingFileAsksForNoPlan(): void
    {
        $this->aReadWaits = false;
        $this->pending->expects(self::never())->method('nextFollowUp');
        $this->jobs->expects(self::once())->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->handler->expects(self::never())->method('launch');

        self::assertTrue($this->duty()->tick()->isNoOp());
    }

    /**
     * The unfinished run settles the rows it reads, so a second launch would only wait behind
     * it, and no plan is read meanwhile, because the plan's reads cost a pass over every row
     * the run is reading.
     */
    public function testAnUnfinishedRunHoldsTheNextLaunchWithoutAPlan(): void
    {
        $this->pending->expects(self::never())->method('nextFollowUp');
        $this->jobs->expects(self::once())->method('countActiveByTaskKey')->willReturn(Result::successWithInt(1));
        $this->handler->expects(self::never())->method('launch');

        self::assertTrue($this->duty()->tick()->isNoOp());
    }

    /**
     * 519 19: a new Set Episode Order adds a read that falls due a minute later while a run waits in
     * the queue to look again later, so the duty wakes that run for the read, at the time it falls due,
     * with the time on its row.
     */
    public function testAWaitingRunIsWokenForASeriesReadThatFallsDueSooner(): void
    {
        $due = time() + 60;
        $followUps = self::createStub(OrderFollowUpRepository::class);
        $followUps->method('firstDue')->willReturn(Result::successWithString(DbClock::fromTimestamp($due)));
        $this->orderFollowUps = $followUps;
        $this->pending->expects(self::never())->method('nextFollowUp');
        $this->jobs->expects(self::once())->method('countActiveByTaskKey')->willReturn(Result::successWithInt(1));
        $this->handler->expects(self::never())->method('launch');
        $this->handler->expects(self::once())->method('wakeWaitingRuns')
            ->with(TaskKeys::of(FinishMediaServerReadsSystemTask::class), DbClock::fromTimestamp($due), self::stringStartsWith('A media server does not show a series in its new episode order yet, so this run looks again at '))
            ->willReturn(Result::successWithInt(1));

        self::assertTrue($this->duty()->tick()->isSuccess());
    }

    /** A run that waits while no series read waits is left to look when it asked. */
    public function testAWaitingRunWithNoSeriesReadDueIsLeft(): void
    {
        $this->pending->expects(self::never())->method('nextFollowUp');
        $this->jobs->expects(self::once())->method('countActiveByTaskKey')->willReturn(Result::successWithInt(1));
        $this->handler->expects(self::never())->method('launch');
        $this->handler->expects(self::never())->method('wakeWaitingRuns');

        self::assertTrue($this->duty()->tick()->isNoOp());
    }

    /**
     * A restart finds every read that fell due while Tabularr was down, and after a library's first
     * scan those can be most of its files, so a run for files alone that starts in the first five
     * minutes after the background runner first started waits on its row until the startup wait ends.
     */
    public function testARunForFilesStartedDuringTheStartupWaitWaitsForItsEnd(): void
    {
        $this->sinceRunnerStart = 60;
        $this->pending->expects(self::once())->method('nextFollowUp')->willReturn(new MediaServerFollowUpPlan(['/m/One'], 'Plex: 1 file in 1 title (One). Read 1 of 3.', time() - 1));
        $this->jobs->expects(self::once())->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->handler->expects(self::never())->method('launch');
        $this->handler->expects(self::once())->method('launchDelayed')->with([
            'task_key'       => TaskKeys::of(FinishMediaServerReadsSystemTask::class),
            'target_paths'   => ['/m/One'],
            'trigger_source' => 'auto',
            'target_summary' => 'Plex: 1 file in 1 title (One). Read 1 of 3.',
            'startup_wait'   => true,
        ], SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60)->willReturn(Result::successWithArray(['job_id' => 7, 'status' => 'queued']));

        self::assertTrue($this->duty()->tick()->isSuccess());
    }

    /**
     * A series read falls due at the time a person's Set Episode Order set, so it starts at once in
     * the startup wait too, and takes the files that are due with it.
     */
    public function testASeriesReadIsNeverHeldByTheStartupWait(): void
    {
        $this->sinceRunnerStart = 60;
        $followUps = self::createStub(OrderFollowUpRepository::class);
        $followUps->method('firstDue')->willReturn(Result::successWithString(DbClock::fromTimestamp(time() - 1)));
        $this->orderFollowUps = $followUps;
        $this->pending->expects(self::once())->method('nextFollowUp')->willReturn(new MediaServerFollowUpPlan(['/m/One'], 'Plex: 1 file in 1 title (One). Read 1 of 3.', time() - 1));
        $this->jobs->expects(self::once())->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->handler->expects(self::never())->method('launchDelayed');
        $this->handler->expects(self::once())->method('launch')->with(self::callback(
            static fn(array $input): bool => $input['target_paths'] === ['/m/One'],
        ))->willReturn(Result::successWithArray(['job_id' => 7, 'status' => 'starting']));

        self::assertTrue($this->duty()->tick()->isSuccess());
    }

    public function testAPassRunsOncePerTickInterval(): void
    {
        $this->pending->expects(self::exactly(2))->method('nextFollowUp')->willReturn(null);
        $this->jobs->expects(self::exactly(2))->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $this->handler->expects(self::never())->method('launch');
        $duty = $this->duty();

        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertNoOp($duty->tick());
        $this->clock->advance(10);
        self::assertSame(5, $duty->secondsUntilNextTick());
        self::assertNoOp($duty->tick());
        $this->clock->advance(5);
        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertNoOp($duty->tick());
    }

    private function duty(): FinishMediaServerReadsDuty
    {
        $waiting = self::createStub(MediaServerOwedReadRepository::class);
        $waiting->method('anyWaiting')->willReturnCallback(fn(): Result => Result::successWithBool($this->aReadWaits));
        $noFollowUps = self::createStub(OrderFollowUpRepository::class);
        $noFollowUps->method('firstDue')->willReturn(Result::successWithString(''));

        return new FinishMediaServerReadsDuty(
            $waiting,
            $this->orderFollowUps ?? $noFollowUps,
            $this->pending,
            $this->afterStartupLauncher($this->handler),
            new TaskRegistry(),
            $this->jobs,
            $this->clock,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            new DateFormatterFactory(self::createStub(Config::class), new AutomaticSettings()),
        );
    }
}
