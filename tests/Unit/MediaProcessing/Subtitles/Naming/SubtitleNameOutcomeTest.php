<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Naming;

use App\MediaProcessing\Subtitles\Naming\SubtitleNameChange;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameConflict;
use App\MediaProcessing\Subtitles\Naming\SubtitleNameOutcome;
use App\MediaProcessing\Subtitles\Naming\SubtitleTrackState;
use PHPUnit\Framework\TestCase;

final class SubtitleNameOutcomeTest extends TestCase
{
    public function testAnApplyWritesAChangeUnlessItsTakenNameIsSkipped(): void
    {
        $outcome = static fn(bool $modified, bool $taken, SubtitleNameConflict $choice): SubtitleNameOutcome => new SubtitleNameOutcome(
            'external:1:/a.srt',
            new SubtitleNameChange(onConflict: $choice),
            true,
            new SubtitleTrackState('', false, false, false, false),
            new SubtitleTrackState('en', false, false, false, false),
            'a.srt',
            'a.en.srt',
            $modified,
            $taken,
            $taken ? 'a.1.en.srt' : '',
        );

        self::assertTrue($outcome(true, false, SubtitleNameConflict::Skip)->writes());
        self::assertFalse($outcome(true, true, SubtitleNameConflict::Skip)->writes());
        self::assertTrue($outcome(true, true, SubtitleNameConflict::Replace)->writes());
        self::assertTrue($outcome(true, true, SubtitleNameConflict::KeepBoth)->writes());
        self::assertFalse($outcome(false, false, SubtitleNameConflict::Replace)->writes());
        self::assertTrue($outcome(true, false, SubtitleNameConflict::Skip)->isExternal());
    }

    public function testATrackStateEqualsOnlyTheSameLanguageAndMarks(): void
    {
        $state = new SubtitleTrackState('en', false, false, true, false);

        self::assertTrue($state->equals(new SubtitleTrackState('en', false, false, true, false)));
        self::assertFalse($state->equals(new SubtitleTrackState('en', false, false, true, true)), 'Setting the flag a title already names is a change.');
        self::assertFalse($state->equals(new SubtitleTrackState('fr', false, false, true, false)));
        self::assertFalse($state->equals(new SubtitleTrackState('en', false, false, true, false, visualImpaired: true)));
        self::assertFalse($state->equals(new SubtitleTrackState('en', false, false, true, false, commentary: true)));
        self::assertFalse($state->equals(new SubtitleTrackState('en', false, false, true, false, original: true)));
        self::assertFalse($state->equals(new SubtitleTrackState('en', false, false, true, false, title: 'English')));
    }
}
