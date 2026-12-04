<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackSnapshot;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see TrackSnapshot::flag}. A named flag lookup that returns the stored state, or
 * TrackFlagState::Unknown when the flag was never captured (so callers never see a null and
 * can branch on the explicit tri-state).
 */
final class TrackSnapshotTest extends TestCase
{
    /**
 * @param array<string, TrackFlagState> $flags
 */
    private static function snapshot(array $flags): TrackSnapshot
    {
        return new TrackSnapshot(
            uid: null,
            streamKind: StreamKind::Audio,
            streamOrder: 0,
            streamKindOrder: 0,
            language: 'en',
            rawLanguage: 'en',
            title: '',
            format: 'AAC',
            channels: 2,
            channelLayout: 'stereo',
            serviceKind: '',
            flags: $flags,
        );
    }

    public function testFlagReturnsTheStoredState(): void
    {
        $snapshot = self::snapshot(['default' => TrackFlagState::KnownTrue]);

        self::assertSame(TrackFlagState::KnownTrue, $snapshot->flag('default'));
    }

    public function testAMissingFlagFallsBackToUnknown(): void
    {
        // Never-captured flag to Unknown, not null and not a false default.
        $snapshot = self::snapshot(['default' => TrackFlagState::KnownTrue]);

        self::assertSame(TrackFlagState::Unknown, $snapshot->flag('forced'));
    }

    public function testAStoredKnownFalseIsNotTreatedAsMissing(): void
    {
        // KnownFalse is a real captured value; the ?? fallback must not swallow it.
        $snapshot = self::snapshot(['forced' => TrackFlagState::KnownFalse]);

        self::assertSame(TrackFlagState::KnownFalse, $snapshot->flag('forced'));
    }
}
