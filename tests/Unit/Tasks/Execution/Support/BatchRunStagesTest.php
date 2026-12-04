<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Progress\Stage;
use App\Core\Progress\StageState;
use App\Tasks\Execution\Support\BatchRunStages;
use PHPUnit\Framework\TestCase;

/**
 * The stage checklist every batch run reports to the task monitor's side panel.
 */
final class BatchRunStagesTest extends TestCase
{
    public function testARunStartsFindingFiles(): void
    {
        self::assertSame(
            ['find' => 'active', 'match' => 'pending', 'process' => 'pending', 'finish' => 'pending'],
            self::states(new BatchRunStages()),
        );
    }

    /** Discovery closes Find and Match together, because one pass does both. */
    public function testDiscoveryClosesTheFirstTwoStages(): void
    {
        $stages = new BatchRunStages();
        $stages->discovered();

        self::assertSame(
            ['find' => 'done', 'match' => 'done', 'process' => 'active', 'finish' => 'pending'],
            self::states($stages),
        );
    }

    /** Processing counts files, and a later batch's discovery does not reopen the list. */
    public function testProcessingCountsFilesAndALaterDiscoveryChangesNothing(): void
    {
        $stages = new BatchRunStages();
        $stages->discovered();
        $stages->progressed(214, 318);
        $stages->discovered();

        $process = self::stage($stages, 'process');
        self::assertSame(StageState::Active, $process->state);
        self::assertSame(214, $process->done);
        self::assertSame(318, $process->total);
        self::assertSame('done', self::states($stages)['find']);
    }

    public function testTheRunEndsWithEveryStageDone(): void
    {
        $stages = new BatchRunStages();
        $stages->discovered();
        $stages->progressed(3, 3);
        $stages->processed();
        self::assertSame('active', self::states($stages)['finish']);

        $stages->finished();
        self::assertSame(
            ['find' => 'done', 'match' => 'done', 'process' => 'done', 'finish' => 'done'],
            self::states($stages),
        );
    }

    public function testUpdatesReopenForEachTitleWhileFileProcessingRemainsActive(): void
    {
        $stages = new BatchRunStages(true);
        $stages->discovered();
        $stages->progressed(1, 3);
        $stages->updateStarted('/lib/Show A');

        self::assertSame('active', self::states($stages)['process']);
        self::assertSame('active', self::states($stages)['connections']);
        self::assertSame('Show A', self::stage($stages, 'connections')->note);

        $stages->updateFinished();
        $stages->updateStarted('/lib/Show A');
        $stages->updateFinished();
        $stages->progressed(2, 3);
        $stages->updateStarted('/lib/Show B');

        self::assertSame('active', self::states($stages)['process']);
        self::assertSame('active', self::states($stages)['connections']);
        self::assertSame('Show B', self::stage($stages, 'connections')->note);
        self::assertNull(self::stage($stages, 'connections')->elapsedMs);

        $stages->updateFinished();
        $stages->processed();
        self::assertSame('done', self::states($stages)['connections']);
    }

    public function testUnusedOptionalUpdatesAreSkipped(): void
    {
        $stages = new BatchRunStages(true);
        $stages->discovered();
        $stages->processed();

        self::assertSame('skipped', self::states($stages)['connections']);
        self::assertSame('active', self::states($stages)['finish']);
    }

    /** @return array<string, string> */
    private static function states(BatchRunStages $stages): array
    {
        $states = [];
        foreach ($stages->snapshot()->stages as $stage) {
            $states[$stage->key] = $stage->state->value;
        }
        return $states;
    }

    private static function stage(BatchRunStages $stages, string $key): Stage
    {
        foreach ($stages->snapshot()->stages as $stage) {
            if ($stage->key === $key) {
                return $stage;
            }
        }
        self::fail('No stage ' . $key);
    }

    public function testLaterDiscoveryDoesNotReopenCompletedProcessing(): void
    {
        $stages = new BatchRunStages();
        $stages->discovered();
        $stages->processed();
        $stages->discovered();

        self::assertSame(
            ['find' => 'done', 'match' => 'done', 'process' => 'done', 'finish' => 'active'],
            self::states($stages),
        );
        self::assertNotNull(self::stage($stages, 'match')->elapsedMs);
    }

}
