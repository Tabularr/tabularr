<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Tasks\System\UpdateLibraryStatisticsTaskLauncher;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Covers deduplication, the auto cool-down, and how a scoped launch names its library.
 *
 * There is no "wait a minute first" case here. That wait lives on the panel's trigger.
 * See {@see \Tests\Unit\Web\Views\LibraryStatsPanelStaleComputeTest}. The only clock this
 * class could consult is process age, which is not page load. A hold anchored here
 * shipped once and never declined a single launch on a running server.
 */
final class UpdateLibraryStatisticsTaskLauncherTest extends TestCase
{
    /** @return iterable<string, array{int|null, bool}> */
    public static function activeCounts(): iterable
    {
        yield 'no active job' => [0, false];
        yield 'one active job' => [1, true];
        yield 'several active jobs' => [3, true];
        yield 'unreadable census' => [null, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('activeCounts')]
    public function testTheSpinnerUsesOnlyTheActiveJobCensus(?int $count, bool $active): void
    {
        $repository = $this->createMock(TaskJobRepository::class);
        $repository->expects(self::once())->method('countActiveByTaskKey')->with(TaskKeys::of(UpdateLibraryStatisticsSystemTask::class))
            ->willReturn($count === null ? Result::databaseFailure('Census unavailable.') : Result::successWithInt($count));
        $repository->expects(self::never())->method('countFinishedWithinSeconds');
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        self::assertSame($active, $this->makeLauncher($repository, $handler)->isRunActive());
    }

    public function testActiveTaskDeduplicatesWithoutLaunching(): void
    {
        $repository = $this->createMock(TaskJobRepository::class);
        $repository->expects(self::once())
            ->method('countActiveByTaskKey')
            ->with(TaskKeys::of(UpdateLibraryStatisticsSystemTask::class))
            ->willReturn(Result::successWithInt(1));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        $launcher = $this->makeLauncher($repository, $handler);

        self::assertFalse($launcher->launchIfNotActive(null));
    }

    public function testInactiveTaskLaunchesAllLibraries(): void
    {
        $repository = $this->idleRepository();
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())
            ->method('launch')
            ->with([
                'task_key' => TaskKeys::of(UpdateLibraryStatisticsSystemTask::class),
                'options' => [],
                'trigger_source' => 'auto',
            ])
            ->willReturn(Result::success());

        $launcher = $this->makeLauncher($repository, $handler);

        self::assertTrue($launcher->launchIfNotActive(null));
    }

    /** A launch the task handler refused or folded into another run queued nothing. */
    public function testALaunchThatQueuedNothingIsNotReportedAsOne(): void
    {
        foreach ([Result::runtimeFailure('The queue could not be written.'), Result::noOp('Already queued.')] as $refusal) {
            $handler = self::createStub(TaskHandler::class);
            $handler->method('launch')->willReturn($refusal);
            $repository = self::createStub(TaskJobRepository::class);
            $repository->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));

            self::assertFalse($this->makeLauncher($repository, $handler)->launchIfNotActive(null, bypassCooldown: true));
        }
    }

    /**
     * The library id is an option, and the launch names no target path at all.
     *
     * It traveled as the pseudo-path `__library_stats_library_id:42` until the launch
     * guard began refusing every target outside a library root. That guard reads a library
     * id as a path on the host, so a scoped launch was refused with a warning while the
     * scan that asked for it still reported success.
     * {@see \Tests\Unit\Library\Statistics\LibraryStatsLaunchAcceptedTest} holds the
     * launch against the real guard.
     */
    public function testScopedLaunchCarriesTheLibraryAsAnOption(): void
    {
        $repository = $this->idleRepository();
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())
            ->method('launch')
            ->with([
                'task_key' => TaskKeys::of(UpdateLibraryStatisticsSystemTask::class),
                'options' => [UpdateLibraryStatisticsSystemTask::LIBRARY_ID_OPTION => 42],
                'trigger_source' => 'auto',
            ])
            ->willReturn(Result::success());

        $launcher = $this->makeLauncher($repository, $handler);

        self::assertTrue($launcher->launchIfNotActive(42));
    }

    /**
     * The brake on the spin loop. Nothing is active between two iterations of a
     * relaunch loop, so "not active" alone lets an unbounded sequence of runs
     * through: one per panel render, and each finished run re-renders the panel.
     */
    public function testAutoLaunchIsRefusedWhileARecentRunIsInsideTheCooldown(): void
    {
        $repository = $this->createMock(TaskJobRepository::class);
        $repository->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $repository->expects(self::once())
            ->method('countFinishedWithinSeconds')
            ->with(
                TaskKeys::of(UpdateLibraryStatisticsSystemTask::class),
                SettingsRegistry::LIBRARY_STATS_AUTO_RELAUNCH_COOLDOWN_SECONDS,
            )
            ->willReturn(Result::successWithInt(1));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        $launcher = $this->makeLauncher($repository, $handler);

        self::assertFalse($launcher->launchIfNotActive(null));
    }

    /**
     * A trigger that answers to an event rather than to a render cannot re-arm itself,
     * so the brake does not apply and is not even consulted. The Recalculate click, or
     * a scan warming a library that has no payload yet, is that kind of trigger.
     */
    public function testCooldownBypassLaunchesAnyway(): void
    {
        $repository = $this->createMock(TaskJobRepository::class);
        $repository->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $repository->expects(self::never())->method('countFinishedWithinSeconds');
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->willReturn(Result::success());

        $launcher = $this->makeLauncher($repository, $handler);

        self::assertTrue($launcher->launchIfNotActive(null, bypassCooldown: true));
    }

    /** An unreadable jobs table must fail toward the brake, not past it. */
    public function testUnreadableJobHistoryHoldsBackTheAutoLaunch(): void
    {
        $repository = self::createStub(TaskJobRepository::class);
        $repository->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $repository->method('countFinishedWithinSeconds')
            ->willReturn(Result::databaseFailure('jobs unreadable')->withCategory('test'));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        $launcher = $this->makeLauncher($repository, $handler);

        self::assertFalse($launcher->launchIfNotActive(null));
    }

    /** Nothing running, nothing finished recently. */
    private function idleRepository(): TaskJobRepository
    {
        $repository = self::createStub(TaskJobRepository::class);
        $repository->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $repository->method('countFinishedWithinSeconds')->willReturn(Result::successWithInt(0));

        return $repository;
    }

    private function makeLauncher(
        TaskJobRepository $repository,
        TaskHandler       $handler,
    ): UpdateLibraryStatisticsTaskLauncher {
        return new UpdateLibraryStatisticsTaskLauncher(
            $repository,
            $handler,
            self::createStub(ResultHandler::class),
            new TaskRegistry(),
        );
    }
}
