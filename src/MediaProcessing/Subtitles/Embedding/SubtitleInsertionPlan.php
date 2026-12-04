<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\PlannedTrack;

/** Plans a new forced subtitle before the existing subtitle tracks. */
final readonly class SubtitleInsertionPlan
{
    /** @param list<PlannedTrack> $tracks */
    public function __construct(public PlannedTrack $addition, public array $tracks) {}
}
