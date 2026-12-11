<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Progress\Stage;
use App\Core\Progress\StageState;
use App\Tasks\Execution\Support\StepStages;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\StageRows;

final class StepStagesTest extends TestCase
{
    /** The reporter carries the checklist from the first event on, with the first step running. */
    public function testEndingAStepStartsTheNext(): void
    {
        $rows = StageRows::watch();
        $steps = StepStages::declare(['One', 'Two', 'Three'], $rows->reporter());
        self::assertSame([['One', 'active', ''], ['Two', 'pending', ''], ['Three', 'pending', '']], $rows->rows());

        $steps->done('3 removed');
        $steps->failed('The disk is full.');
        self::assertSame([['One', 'done', '3 removed'], ['Two', 'failed', 'The disk is full.'], ['Three', 'active', '']], $rows->rows());

        $steps->done();
        self::assertSame(['Three', 'done', ''], $rows->rows()[2]);
    }

    /** A step that had nothing to do and a step whose work failed are two states, so a failure never reads "nothing to do". */
    public function testAStepWithNothingToDoIsNotAFailedStep(): void
    {
        $rows = StageRows::watch();
        $steps = StepStages::declare(['Empty', 'Broken'], $rows->reporter());
        $steps->leftOut('Nothing was found.');
        $steps->failed('Lab Plex did not answer.');

        self::assertSame([['Empty', 'skipped', 'Nothing was found.'], ['Broken', 'failed', 'Lab Plex did not answer.']], $rows->rows());
    }

    public function testTheRunningStepCountsAndTheRunHasMetrics(): void
    {
        $rows = StageRows::watch();
        $steps = StepStages::declare(['Read'], $rows->reporter());
        $steps->advance(2, 5, 'reading accounts');
        $steps->count([['label' => 'Marks', 'value' => 12]]);

        $stage = $steps->snapshot()->stages[0];
        self::assertInstanceOf(Stage::class, $stage);
        self::assertSame([StageState::Active, 2, 5, 'reading accounts'], [$stage->state, $stage->done, $stage->total, $stage->note]);
        self::assertSame(['Marks' => 12], $rows->metrics());
    }
}
