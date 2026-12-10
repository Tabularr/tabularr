<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Timing\SpeechAlignment;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use App\Web\Services\SubtitleManager\SubtitleSpeechSyncStep;
use PHPUnit\Framework\TestCase;

/** The figures Sync to Speech shows under what the check found. */
final class SubtitleSpeechSyncStepTest extends TestCase
{
    public function testACheckThatLinedTheCuesUpShowsItsCoverageAndHowClearlyItWon(): void
    {
        $alignment = SpeechAlignment::lined(76, [SubtitleSyncPart::everyLine(1.0, -2_700)], [3.8], 76, 0.74, 3.8, 1.4, [SubtitleSpeed::None], 1.0, 1.0, -2_700, 1.0);

        $facts = SubtitleSpeechSyncStep::facts(self::checkOf($alignment));

        self::assertSame(['Audio', 'Spoken lines', 'Clearer than the next'], array_column($facts, 'label'));
        self::assertSame('76 of 76, over 74% of the video', $facts[1]['value']);
        self::assertSame('3.8 times, 1.4 times needed', $facts[2]['value']);
    }

    public function testACheckWithTooFewLinesShowsNoFigureItNeverMeasured(): void
    {
        $alignment = SpeechAlignment::refused(38, SpeechRefusal::TooFewLines, 38, 0.0, 0.0, 1.4, [], 0.0, 0.0, 0, 1.0);

        $facts = SubtitleSpeechSyncStep::facts(self::checkOf($alignment));

        self::assertSame(['Audio', 'Spoken lines'], array_column($facts, 'label'));
        self::assertSame('38 of 38', $facts[1]['value']);
    }

    private static function checkOf(SpeechAlignment $alignment): SpeechCheck
    {
        $profile = new SpeechProfile(str_repeat("\x80", 20_000), -10.0, new SpeechAudioTrack(1, 'aac', 2, 'stereo', 'en', ''), SpeechChannel::Downmix);

        return SpeechCheck::ofAlignment($alignment, $profile, 'English', 700_000, '2026-12-10 14:00:00');
    }
}
