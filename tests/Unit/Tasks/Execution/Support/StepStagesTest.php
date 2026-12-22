<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Progress\Stage;
use App\Core\Progress\StageState;
use App\Tasks\Execution\Support\StepStages;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * A step that finished and left part of its work undone, such as a server with one account it
     * could not read, is a state of its own, so it never shows the check mark of a step that did
     * all its work. On develop 528e928e9 Save Watch History showed such a step "done".
     */
    public function testAStepThatLeftPartOfItsWorkUndoneIsNotDone(): void
    {
        $rows = StageRows::watch();
        $steps = StepStages::declare(['Lab Jellyfin', 'Lab Emby'], $rows->reporter());
        $steps->doneWithErrors('1 account, 0 marks, 1 account not read');

        self::assertSame(['Lab Jellyfin', 'partial', '1 account, 0 marks, 1 account not read'], $rows->rows()[0]);
        self::assertSame(['Lab Emby', 'active', ''], $rows->rows()[1]);
    }

    /**
     * A step whose list of what failed holds rows ends with errors when it is ended as done, so no
     * task can show the check mark of a step that did all its work over failures, and its count says
     * how many of the items it went through did not fail. On develop 8b1c1ca59 Restore Watch History
     * showed "done 4 / 4" with the check mark while all 4 marks failed.
     */
    #[DataProvider('failures')]
    public function testAStepWhoseFailuresAreListedEndsWithErrorsAndCountsWhatHeld(int $failed, string $state, int $held): void
    {
        $rows = StageRows::watch();
        $steps = StepStages::declare(['Restore marks', 'After'], $rows->reporter());
        $steps->advance(4, 4);
        $steps->listFailed('Marks Not Restored', ['Episode', 'Account', 'Why'], array_fill(0, $failed, ['S01E01', 'Robin', 'The server did not keep it.']));
        $steps->done('1 account');

        $stage = $steps->snapshot()->stages[0];
        self::assertInstanceOf(Stage::class, $stage);
        self::assertSame([StageState::from($state), $held, 4, '1 account'], [$stage->state, $stage->done, $stage->total, $stage->note]);
        self::assertSame(['After', 'active', ''], $rows->rows()[1]);
        $steps->done();
        self::assertSame(['After', 'done', ''], $rows->rows()[1], 'The failures were the step\'s that ran when they were listed.');
    }

    /** A step that lists failures without counting anything keeps no count, not the count of the step before it. */
    public function testAStepThatCountedNothingIsNotGivenTheCountOfTheStepBefore(): void
    {
        $rows = StageRows::watch();
        $steps = StepStages::declare(['Read', 'Write'], $rows->reporter());
        $steps->advance(4, 4);
        $steps->done();
        $steps->listFailed('Not Written', ['File', 'Why'], [['a.mkv', 'The disk is full.']]);
        $steps->done();

        $stage = $steps->snapshot()->stages[1];
        self::assertInstanceOf(Stage::class, $stage);
        self::assertSame([StageState::Partial, null, null], [$stage->state, $stage->done, $stage->total]);
    }

    /** @return iterable<string, array{int, string, int}> */
    public static function failures(): iterable
    {
        yield 'every item failed' => [4, 'partial', 0];
        yield 'one item failed' => [1, 'partial', 3];
        yield 'nothing failed' => [0, 'done', 4];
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
