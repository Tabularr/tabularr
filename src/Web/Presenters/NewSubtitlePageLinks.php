<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MediaProcessing\Subtitles\Checks\NewSubtitleLinks;
use App\Web\Config\AppDestination;
use App\Web\Controllers\NewSubtitlesController;

/**
 * The addresses of the New Subtitles page for the toast of a Bazarr download. Review opens the
 * page with `review` naming the row, and the page opens Edit Subtitles on that row's subtitle as
 * it loads.
 */
final class NewSubtitlePageLinks implements NewSubtitleLinks
{
    public function page(): string
    {
        return AppLink::url(AppDestination::NewSubtitles);
    }

    public function review(int $newSubtitleId): string
    {
        return $this->page() . '?' . NewSubtitlesController::REVIEW_QUERY . '=' . $newSubtitleId;
    }
}
