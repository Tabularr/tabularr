<?php

declare(strict_types=1);

namespace Tests\Support\Speech;

use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Timing\SpeechAlignment;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;

/**
 * Checks against the speech as a test needs them: one that found these parts, one the aligner
 * refused, and one that waits, each listened to on an English track of a video of 1,000 seconds.
 */
final class SpeechCheckExamples
{
    /** @param list<SubtitleSyncPart> $parts */
    public static function lined(array $parts, int $lines = 400): SpeechCheck
    {
        $offset = $parts === [] ? 0 : $parts[0]->offsetMs;

        return SpeechCheck::ofAlignment(
            SpeechAlignment::lined($lines, $parts, array_fill(0, count($parts), 8.0), $lines, 0.9, 8.0, 1.4, [SubtitleSpeed::None], 1.0, 1.0, $offset, 1.0),
            self::profile(),
            'English',
            1_000_000,
            '2026-12-09 10:00:00',
        );
    }

    /** A check whose lines start this many milliseconds after the speech, so the change moves them earlier. */
    public static function late(int $ms): SpeechCheck
    {
        return self::lined([SubtitleSyncPart::everyLine(1.0, -$ms)]);
    }

    public static function refused(SpeechRefusal $refusal = SpeechRefusal::NotClearlyBest): SpeechCheck
    {
        return SpeechCheck::ofAlignment(
            SpeechAlignment::refused(400, $refusal, 400, 0.6, 1.1, 1.4, [SubtitleSpeed::None], 0.2, 0.3, 0, 1.0),
            self::profile(),
            'English',
            1_000_000,
            '2026-12-09 10:00:00',
        );
    }

    /** A check refused because its parts would put this many of the subtitle's lines out of order. */
    public static function crossing(int $crossingLines = 26_421, int $lineCount = 28_193): SpeechCheck
    {
        return SpeechCheck::ofAlignment(
            SpeechAlignment::lined($lineCount, [SubtitleSyncPart::range(1, 170, 1.0, 0), SubtitleSyncPart::range(171, null, 1.0, -150_000)], [6.0, 3.0], $lineCount, 0.9, 3.0, 1.3, [SubtitleSpeed::None], 0.8, 0.9, 0, 1.0)->crossing($crossingLines),
            self::profile(),
            'English',
            1_000_000,
            '2026-12-09 10:00:00',
        );
    }

    public static function waiting(): SpeechCheck
    {
        return SpeechCheck::waiting();
    }

    private static function profile(): SpeechProfile
    {
        return new SpeechProfile(str_repeat("\x80", 100_000), -10.0, new SpeechAudioTrack(1, 'eac3', 6, '5.1', 'en', ''), SpeechChannel::Center);
    }
}
