<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use PHPUnit\Framework\TestCase;

final class TrackCompiledStreamTest extends TestCase
{
    public function testConstructorMirrorsSourceLanguageTitleAndSeedsFlagsToLeave(): void
    {
        $track = $this->stream([
            'default' => TrackFlagState::KnownTrue,
            'forced' => TrackFlagState::KnownFalse,
        ], language: 'de', title: 'Kommentar');

        self::assertSame('de', $track->language);
        self::assertSame('Kommentar', $track->title);
        self::assertSame(TrackFlagEdit::Leave, $track->flags['default']);
        self::assertSame(TrackFlagEdit::Leave, $track->flags['forced']);
    }

    public function testProjectedFlagFallsBackToSourceWhenLeft(): void
    {
        $track = $this->stream(['default' => TrackFlagState::KnownTrue]);
        // No edit applied to projection reflects the immutable source value.
        self::assertTrue($track->projectedFlag('default'));
    }

    public function testProjectedFlagHonorsExplicitOnAndOffEdits(): void
    {
        $track = $this->stream(['default' => TrackFlagState::KnownTrue, 'forced' => TrackFlagState::KnownFalse]);
        $track->flags['default'] = TrackFlagEdit::Off;
        $track->flags['forced'] = TrackFlagEdit::On;

        self::assertFalse($track->projectedFlag('default'));
        self::assertTrue($track->projectedFlag('forced'));
    }

    public function testProjectedFlagIsNullWhenSourceUnknownAndLeft(): void
    {
        $track = $this->stream(['commentary' => TrackFlagState::Unknown]);
        self::assertNull($track->projectedFlag('commentary'));
    }

    public function testProjectedFlagForUnseededNameDefaultsToSourceLookup(): void
    {
        // A flag name absent from the seeded set is treated as Leave to source (unknown to null).
        $track = $this->stream([]);
        self::assertNull($track->projectedFlag('original'));
    }

    // --- helpers -----------------------------------------------------------

    /**
 * @param array<string, TrackFlagState> $flags
 */
    private function stream(array $flags, string $language = 'en', string $title = ''): TrackCompiledStream
    {
        $snapshot = TrackSnapshotFactory::create(
            'a',
            StreamKind::Audio,
            0,
            0,
            $language,
            $language,
            $title,
            'AAC',
            2,
            'stereo',
            '',
            $flags,
        );
        return new TrackCompiledStream($snapshot);
    }
}
