<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * The state of a row of the New Subtitles page, which the page's status menu names.
 *
 * A row is Ignored while `media_new_subtitles.ignored_at` is set, whatever else it holds,
 * because a person who chose to ignore a subtitle wants it left alone when its file or its
 * video changes. Otherwise it is Checked while `checked_at` is set, and Waiting when neither is.
 */
enum NewSubtitleStatus: string
{
    /** Nobody has checked the subtitle on its video, and nobody chose to ignore it. */
    case Waiting = 'waiting';

    /** A person checked the subtitle, or its content was already checked on this video. */
    case Checked = 'checked';

    /** A person chose to ignore the subtitle, so it waits for nothing. */
    case Ignored = 'ignored';

    public static function of(?string $checkedAt, ?string $ignoredAt): self
    {
        return match (true) {
            $ignoredAt !== null => self::Ignored,
            $checkedAt !== null => self::Checked,
            default => self::Waiting,
        };
    }
}
