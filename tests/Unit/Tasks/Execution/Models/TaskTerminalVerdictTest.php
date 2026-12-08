<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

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
