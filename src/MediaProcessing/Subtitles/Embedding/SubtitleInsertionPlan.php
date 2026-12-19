<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Embedding;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\PlannedTrack;

/**
 * The new subtitle tracks a mux adds and every track of the output in file order, the new
 * tracks among the source's own.
 */
final readonly class SubtitleInsertionPlan
{
    /**
     * @param list<PlannedTrack> $additions The new tracks, each of which also stands in `$tracks`.
     * @param list<PlannedTrack> $tracks Every track of the output, in file order.
     */
    public function __construct(public array $additions, public array $tracks) {}
}
