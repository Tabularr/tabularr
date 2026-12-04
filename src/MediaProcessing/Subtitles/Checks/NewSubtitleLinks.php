<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * The addresses of the New Subtitles page, which the web layer owns and the toast of a Bazarr
 * download names, so the notifier asks for them through this port rather than spell a page's
 * path itself.
 */
interface NewSubtitleLinks
{
    /** The New Subtitles page. */
    public function page(): string;

    /** The New Subtitles page with Edit Subtitles open on one row's subtitle. */
    public function review(int $newSubtitleId): string;
}
