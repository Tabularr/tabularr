<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\OrderFollowUps;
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
use Tests\Support\Tasks\TaskKeys;

/** The follow-up task is launched when its reads fall due and never queued ahead of them. */
final class FinishMediaServerReadsDutyTest extends TestCase
{
    use AssertsResults;

    private MediaServerOwedReads&MockObject $pending;
    private TaskHandler&MockObject $handler;
    private TaskJobRepository&MockObject $jobs;
    private SettableMonotonicClock $clock;
    private ?OrderFollowUps $orderFollowUps = null;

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
        $followUps = self::createStub(OrderFollowUps::class);
        $followUps->method('firstDue')->willReturn(time() - 1);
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
        $followUps = self::createStub(OrderFollowUps::class);
        $followUps->method('firstDue')->willReturn(time() + 45);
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
        return new FinishMediaServerReadsDuty(
            $this->pending,
            $this->orderFollowUps ?? self::createStub(OrderFollowUps::class),
            $this->handler,
            new TaskRegistry(),
            $this->jobs,
            $this->clock,
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }
}
