<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Models\TaskTerminalVerdict;
use PHPUnit\Framework\TestCase;

/**
 * The one decision of how a run ends, which the worker and the CLI both read. A run that
 * needs attention keeps its message on the job row and closes at warning level.
 */
final class TaskTerminalVerdictTest extends TestCase
{
    public function testARunWithNoOutcomeCompletesQuietly(): void
    {
        $verdict = TaskTerminalVerdict::fromOutcome(null);

        self::assertSame('completed', $verdict->status);
        self::assertSame('Task completed.', $verdict->message);
        self::assertFalse($verdict->needsAttention);
        self::assertNull($verdict->storedMessage());
        self::assertSame('info', $verdict->progressLevel());
    }

    /**
     * A system task's run that its time limit stopped, and that the next run goes on from, ends as
     * Canceled with its line and needs no attention, because nothing it did is lost.
     */
    public function testARunStoppedAtItsTimeLimitIsCanceledAndNeedsNoAttention(): void
    {
        $verdict = TaskTerminalVerdict::fromOutcome(new SystemTaskOutcome('Save Posters stopped at its time limit of 30 minutes, and the next run goes on from there.', stoppedAtTimeLimit: true));

        self::assertSame('canceled', $verdict->status);
        self::assertSame('Save Posters stopped at its time limit of 30 minutes, and the next run goes on from there.', $verdict->message);
        self::assertFalse($verdict->needsAttention);
        self::assertSame('info', $verdict->progressLevel());
    }

    public function testACleanRunKeepsNoMessageOnTheJob(): void
    {
        $verdict = TaskTerminalVerdict::fromOutcome(new TaskRunSummary(total: 3, evaluated: 3, failed: 0, skipped: 0, changed: 3));

        self::assertSame('completed', $verdict->status);
        self::assertFalse($verdict->needsAttention);
        self::assertNull($verdict->storedMessage());
    }

    public function testFailedItemsCompleteWithErrorsAndKeepTheirMessage(): void
    {
        $verdict = TaskTerminalVerdict::fromOutcome(new TaskRunSummary(total: 3, evaluated: 3, failed: 1, skipped: 0, changed: 2));

        self::assertSame('completed_with_errors', $verdict->status);
        self::assertTrue($verdict->needsAttention);
        self::assertSame($verdict->message, $verdict->storedMessage());
        self::assertSame('warning', $verdict->progressLevel());
    }

    /**
     * The verdict says whether the message it keeps on the job row is the failure count sentence,
     * which the row stores beside the message so the Task Dashboard never reads the words again.
     */
    public function testTheVerdictSaysWhetherItsMessageIsTheFailureCountSentence(): void
    {
        $failing = TaskTerminalVerdict::fromOutcome(new TaskRunSummary(total: 3, evaluated: 2, failed: 1, skipped: 0, changed: 2));
        $noted = TaskTerminalVerdict::fromOutcome(new TaskRunSummary(total: 3, evaluated: 2, failed: 1, skipped: 0, changed: 2, closingNote: 'Shorten the folder name.'));

        self::assertTrue($failing->messageIsFailureCount);
        self::assertFalse($noted->messageIsFailureCount);
        self::assertFalse(TaskTerminalVerdict::fromOutcome(null)->messageIsFailureCount);
        self::assertFalse(TaskTerminalVerdict::failed('1 of 1 file failed.')->messageIsFailureCount);
    }

    /** Every file busy is work that did not happen, so it is not routine even though nothing failed. */
    public function testARunThatFoundEveryFileBusyNeedsAttention(): void
    {
        $verdict = TaskTerminalVerdict::fromOutcome(new TaskRunSummary(total: 2, evaluated: 0, failed: 0, skipped: 0, changed: 0, deferred: 2));

        self::assertSame('completed', $verdict->status);
        self::assertTrue($verdict->needsAttention);
        self::assertNotNull($verdict->storedMessage());
    }

    /** A run whose busy files Tabularr tries again by itself leaves a person nothing to do. */
    public function testARunWhoseBusyFilesAreTriedAgainByItselfNeedsNoAttention(): void
    {
        $verdict = TaskTerminalVerdict::fromOutcome(new TaskRunSummary(total: 2, evaluated: 0, failed: 0, skipped: 0, changed: 0, deferred: 2, deferredRetried: true));

        self::assertSame('completed', $verdict->status);
        self::assertFalse($verdict->needsAttention);
        self::assertSame('info', $verdict->progressLevel());
    }

    public function testARunThatCoveredLessThanItsScopeNeedsAttention(): void
    {
        $verdict = TaskTerminalVerdict::fromOutcome(new TaskRunSummary(
            total: 5,
            evaluated: 5,
            failed: 0,
            skipped: 0,
            changed: 0,
            closingSentence: 'Completed, but 1 folder could not be read.',
            scopeIncomplete: true,
        ));

        self::assertSame('completed', $verdict->status);
        self::assertSame('Completed, but 1 folder could not be read.', $verdict->message);
        self::assertSame('Completed, but 1 folder could not be read.', $verdict->storedMessage());
        self::assertSame('warning', $verdict->progressLevel());
    }

    public function testAFailedVerdictKeepsItsMessage(): void
    {
        $verdict = TaskTerminalVerdict::failed('The scan path does not exist.');

        self::assertSame('failed', $verdict->status);
        self::assertSame('The scan path does not exist.', $verdict->storedMessage());
        self::assertSame('warning', $verdict->progressLevel());
    }
}
