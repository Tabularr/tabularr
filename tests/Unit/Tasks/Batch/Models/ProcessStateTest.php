<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Models;

use App\Tasks\Batch\Models\ProcessState;
use PHPUnit\Framework\TestCase;

final class ProcessStateTest extends TestCase
{
    public function testAllCountersStartAtZero(): void
    {
        $state = new ProcessState();

        $this->assertSame(0, $state->getTotalEvaluated());
        $this->assertSame(0, $state->getTotalFailed());
        $this->assertSame(0, $state->getTotalSkipped());
        $this->assertSame(0, $state->getTotalChanged());
        $this->assertSame(0, $state->getTotalMatched());
        $this->assertSame(0, $state->getTotalWouldChange());
        $this->assertSame(0, $state->getTotalItems());
        $this->assertSame(0, $state->getScopeFileCount());
        $this->assertSame(0, $state->getCurrentItemNumber());
        $this->assertFalse($state->isCurrentTitleNeedsUpdate());
    }

    /** The settled count is the resolution triple, and an effect or a subset adds nothing. */
    public function testTheSettledCountIsEvaluatedFailedAndSkipped(): void
    {
        $state = new ProcessState();
        $state->incrementTotalEvaluated();
        $state->incrementTotalChanged();
        $state->incrementTotalFailed();
        $state->incrementTotalSkipped();
        $state->incrementTotalDeferred();
        $state->incrementCurrentFileNumber();
        $state->incrementCurrentFileNumber();
        $state->incrementCurrentFileNumber();
        $state->incrementCurrentFileNumber();

        self::assertSame(3, $state->getSettledItems());
    }

    public function testResetClearsTheDeferredAndReadOnlySubsets(): void
    {
        $state = new ProcessState();
        $state->incrementTotalDeferred(path: '/drop/a.mkv');
        $state->incrementTotalSkippedReadOnly();

        $state->reset();

        self::assertSame(0, $state->getTotalDeferred());
        self::assertSame([], $state->getDeferredPaths());
        self::assertSame(0, $state->getTotalSkippedReadOnly());
    }

    /** A deferral with a path is listed, and one without a path is only counted. */
    public function testDeferredPathsAreListedInOrder(): void
    {
        $state = new ProcessState();
        $state->incrementTotalDeferred(path: '/drop/b.mkv');
        $state->incrementTotalDeferred();
        $state->incrementTotalDeferred(path: '/drop/a.mkv');

        self::assertSame(3, $state->getTotalDeferred());
        self::assertSame(['/drop/b.mkv', '/drop/a.mkv'], $state->getDeferredPaths());
    }

    public function testANegativeScopeCountIsClampedToZero(): void
    {
        $state = new ProcessState();
        $state->setScopeFileCount(-4);

        self::assertSame(0, $state->getScopeFileCount());
    }

    public function testIncrementers(): void
    {
        $state = new ProcessState();

        $state->incrementTotalEvaluated();
        $state->incrementTotalEvaluated();
        $state->incrementTotalFailed();
        $state->incrementTotalSkipped();
        $state->incrementTotalChanged();
        $state->incrementTotalMatched();
        $state->incrementTotalWouldChange();
        $state->incrementCurrentFileNumber();

        $this->assertSame(2, $state->getTotalEvaluated());
        $this->assertSame(1, $state->getTotalFailed());
        $this->assertSame(1, $state->getTotalSkipped());
        $this->assertSame(1, $state->getTotalChanged());
        $this->assertSame(1, $state->getTotalMatched());
        $this->assertSame(1, $state->getTotalWouldChange());
        $this->assertSame(1, $state->getCurrentItemNumber());
    }

    public function testSetters(): void
    {
        $state = new ProcessState();

        $state->setTotalItems(42);
        $state->setScopeFileCount(50);
        $state->setCurrentTitleNeedsUpdate(true);

        $this->assertSame(42, $state->getTotalItems());
        $this->assertSame(50, $state->getScopeFileCount());
        $this->assertTrue($state->isCurrentTitleNeedsUpdate());
    }

    public function testResetZeroesEveryTally(): void
    {
        $state = new ProcessState();
        $state->incrementTotalEvaluated();
        $state->incrementTotalFailed();
        $state->incrementTotalChanged();
        $state->setTotalItems(10);
        $state->setScopeFileCount(12);
        $state->incrementCurrentFileNumber();
        $state->setCurrentTitleNeedsUpdate(true);

        $state->reset();

        $this->assertSame(0, $state->getTotalEvaluated());
        $this->assertSame(0, $state->getTotalFailed());
        $this->assertSame(0, $state->getTotalChanged());
        $this->assertSame(0, $state->getTotalMatched());
        $this->assertSame(0, $state->getTotalWouldChange());
        $this->assertSame(0, $state->getTotalSkipped());
        $this->assertSame(0, $state->getTotalItems());
        $this->assertSame(0, $state->getScopeFileCount());
        $this->assertSame(0, $state->getCurrentItemNumber());
        $this->assertFalse($state->isCurrentTitleNeedsUpdate());
    }

    /**
     * The outside-library subset is reset with the rest, because one worker process drains
     * many jobs and a leaked count would give the next job a sentence about files it never saw.
     */
    public function testTheOutsideLibraryCountIncrementsAndResets(): void
    {
        $state = new ProcessState();
        $state->incrementTotalSkippedOutsideLibrary();
        $state->incrementTotalSkippedOutsideLibrary();

        $this->assertSame(2, $state->getTotalSkippedOutsideLibrary());

        $state->reset();

        $this->assertSame(0, $state->getTotalSkippedOutsideLibrary());
    }
}
