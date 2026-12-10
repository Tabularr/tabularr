<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * Which channel of an audio track a speech profile was read from: the center channel, where the
 * track's layout has one, because films put the dialogue there, or FFmpeg's downmix of every
 * channel to one, where it has none, such as on a stereo track.
 */
enum SpeechChannel: string
{
    case Center = 'center';
    case Downmix = 'downmix';
}
