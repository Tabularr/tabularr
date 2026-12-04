<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe;

use App\Tasks\TrackEdit\Recipe\TrackEdits;
use App\Tasks\TrackEdit\TrackFlagEdit;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see TrackEdits::flag}. The per-flag lookup that falls back to Leave (never claim
 * a property that was not explicitly edited) when a flag has no entry.
 */
final class TrackEditsTest extends TestCase
{
    public function testFlagReturnsTheExplicitEditWhenPresent(): void
    {
        $edits = new TrackEdits(flags: ['forced' => TrackFlagEdit::On]);

        self::assertSame(TrackFlagEdit::On, $edits->flag('forced'));
    }

    public function testFlagFallsBackToLeaveForAnUneditedFlag(): void
    {
        $edits = new TrackEdits(flags: ['forced' => TrackFlagEdit::On]);

        // A flag the recipe never touched is left alone, not cleared.
        self::assertSame(TrackFlagEdit::Leave, $edits->flag('default'));
    }

    public function testFlagFallsBackToLeaveWhenNoFlagsAtAll(): void
    {
        self::assertSame(TrackFlagEdit::Leave, (new TrackEdits())->flag('forced'));
    }

    public function testDefaultsDoNotClaimAnyProperty(): void
    {
        // The class contract: "Leave never claims a property". Verify the neutral defaults.
        $edits = new TrackEdits();

        self::assertSame('leave', $edits->disposition);
        self::assertSame('leave', $edits->languageOperation);
        self::assertSame('leave', $edits->baseTitleOperation);
        self::assertSame([], $edits->flags);
    }
}
