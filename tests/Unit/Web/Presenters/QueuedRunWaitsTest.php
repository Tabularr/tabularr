<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\System\RebuildFileAddedDatesSystemTask;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use App\Web\Presenters\QueuedRunWaits;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * A queued run on the Tasks page names the run that holds it back while it waits, worked out from
 * the runs active when the page is drawn, so the line follows the queue rather than stay as it was
 * when the run was queued.
 */
final class QueuedRunWaitsTest extends TestCase
{
    private const string STORED = 'Waiting for a conflicting task to finish.';

    /**
     * A person's Rebuild Title Metadata queued while Rebuild File Added Dates runs names that run,
     * and once the dating ends it names the merge before it, which it still waits for.
     */
    public function testAPersonsMergeNamesTheRunItWaitsForAsTheQueueMoves(): void
    {
        $person = self::job(6002, self::merge(), 'queued');

        $whileDating = [self::job(6000, self::dating(), 'running'), self::job(6001, self::merge(), 'queued'), $person];
        self::assertSame('Waiting for Rebuild File Added Dates #6000 to finish.', self::lineFor($whileDating, $person));
        self::assertSame(
            'Waiting for Rebuild File Added Dates #6000 to finish.',
            self::lineFor($whileDating, $whileDating[1]),
            'The save\'s own merge waits for the dating too.',
        );

        $afterDating = [self::job(6001, self::merge(), 'running'), $person];
        self::assertSame('Waiting for Rebuild Title Metadata #6001 to finish.', self::lineFor($afterDating, $person));
    }

    /** A dating queued while a merge runs names the merge, because the two tasks conflict both ways. */
    public function testTheDatingNamesTheMergeItWaitsFor(): void
    {
        $dating = self::job(7, self::dating(), 'queued');

        self::assertSame('Waiting for Rebuild Title Metadata #5 to finish.', self::lineFor([self::job(5, self::merge(), 'cancel_requested'), $dating], $dating));
    }

    /** A run nothing holds back, a run that waits for a later start, and a run alone keep their line. */
    public function testARunNothingHoldsBackKeepsItsLine(): void
    {
        $alone = self::job(9, self::merge(), 'queued');
        self::assertSame(self::STORED, self::lineFor([$alone], $alone));

        $later = self::job(10, self::dating(), 'queued', DbClock::fromTimestamp(time() + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS));
        self::assertSame(self::STORED, self::lineFor([self::job(8, self::merge(), 'running'), $later], $later));

        $behindWaiting = self::job(12, self::merge(), 'queued');
        self::assertSame(
            self::STORED,
            self::lineFor([self::job(11, self::merge(), 'queued', DbClock::fromTimestamp(time() + 300)), $behindWaiting], $behindWaiting),
            'A run that waits for a later start holds back no run queued after it.',
        );
    }

    /** @param list<TaskJob> $active */
    private static function lineFor(array $active, TaskJob $job): string
    {
        return QueuedRunWaits::of($active, new TaskRegistry())->lineFor($job, self::STORED);
    }

    private static function dating(): string
    {
        return TaskKeys::of(RebuildFileAddedDatesSystemTask::class);
    }

    private static function merge(): string
    {
        return TaskKeys::of(RebuildTitleMetadataSystemTask::class);
    }

    private static function job(int $id, string $taskKey, string $status, ?string $notBefore = null): TaskJob
    {
        return new TaskJob(
            id               : $id,
            taskKey          : $taskKey,
            status           : $status,
            percent          : 0,
            targetPaths      : [],
            triggerSource    : 'auto',
            latestLogLine    : self::STORED,
            errorMessage     : null,
            resultTotal      : 0,
            resultEvaluated  : 0,
            resultFailed     : 0,
            resultSkipped    : 0,
            resultChanged    : 0,
            options          : [],
            plan             : [],
            workerPid        : null,
            cancelRequestedAt: null,
            canceledAt       : null,
            queuedAt         : '2026-12-14 22:26:53',
            startedAt        : null,
            finishedAt       : null,
            createdAt        : '2026-12-14 22:26:53',
            updatedAt        : '2026-12-14 22:26:53',
            notBefore        : $notBefore,
        );
    }
}
