<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * What a check of a subtitle against the speech of its video found, as New Subtitles names it
 * in an alert. Every kind but {@see InSync} and {@see Waiting} asks for a look.
 */
enum SpeechCheckKind: string
{
    /** The check waits for Read Audio for Subtitle Checks. */
    case Waiting = 'waiting';

    /** The lines start with the speech, so nothing moves. */
    case InSync = 'in_sync';

    /** One shift moves every line earlier, because the lines start after the speech. */
    case Late = 'late';

    /** One shift moves every line later, because the lines start before the speech. */
    case Early = 'early';

    /** A frame rate conversion, with or without a shift. */
    case Speed = 'speed';

    /** A slow drift, a speed that is no frame rate conversion. */
    case Drift = 'drift';

    /** No shift, but lines of a scene the video lacks, which the sync takes out. */
    case Cut = 'cut';

    /** Several parts, for a video cut differently, ad breaks, or two discs. */
    case Parts = 'parts';

    /** The speech does not line the subtitle up clearly enough to move it. */
    case Unclear = 'unclear';

    /** The subtitle has too few spoken lines to line up. */
    case TooFewLines = 'too_few_lines';

    /** The video has only dubbed audio, which is timed to its own speech. */
    case OnlyDub = 'only_dub';

    /** Tabularr could not read the speech of the video. */
    case NotRead = 'not_read';

    /** Whether a row shows it as an alert that asks for a look. */
    public function asksForALook(): bool
    {
        return $this !== self::InSync && $this !== self::Waiting;
    }

    /** Whether the check found a change that Sync to Audio writes. */
    public function hasChange(): bool
    {
        return in_array($this, [self::Late, self::Early, self::Speed, self::Drift, self::Cut, self::Parts], true);
    }
}
