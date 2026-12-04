<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Core\Utils\Cast;

/**
 * What the preview player does when the browser says it cannot decode a file's video
 * stream. It is the stored value of `ui.player_video_transcode`.
 *
 * The decision it governs is whether the server may spend a live H.264 encode, not which
 * codec to use. Only the browser knows whether the conversion is needed, because HEVC
 * decoding is a hardware capability and the same file plays on one machine and not the
 * next. See docs/VIDEO_PREVIEW_PLAYBACK.md. Only the person watching knows whether a
 * full-rate encode running for the length of the film is a price they want to pay on this
 * server.
 *
 * The enum exists so that "anything unrecognized means ask" is written once. A stored
 * value that has drifted, from a hand-edited row or a bundle from a newer version, lands
 * on the option that spends nothing without permission rather than on
 * {@see self::Always}.
 */
enum VideoTranscodePrompt: string
{
    /** Offer the conversion and wait for an answer. The default. */
    case Ask = 'ask';

    /** Convert without asking, which is what the player does with no setting stored. */
    case Always = 'always';

    /** Never convert; report the file as unplayable in this browser. */
    case Never = 'never';

    /**
     * The mode a stored setting value names, defaulting to {@see self::Ask}.
     */
    public static function fromSetting(mixed $raw): self
    {
        return self::tryFrom(strtolower(trim(Cast::toString($raw ?? '')))) ?? self::Ask;
    }
}
