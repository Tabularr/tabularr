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

    /**
     * Where each new track stands among the subtitle tracks of the output, in the order of
     * `$additions`: its own place, counted from 0 as ffmpeg's `0:s:N` counts it, and the place of
     * the track it was made from, which the output keeps right before it.
     *
     * @return list<array{ordinal: int, sourceOrdinal: int}>
     */
    public function placements(): array
    {
        $ordinal = -1;
        $sourceOrdinal = -1;
        $placed = [];
        foreach ($this->tracks as $track) {
            if (!$track->source->isSubtitle()) {
                continue;
            }
            $ordinal++;
            $new = array_search($track, $this->additions, true);
            if ($new === false) {
                $sourceOrdinal = $ordinal;
            } else {
                $placed[$new] = ['ordinal' => $ordinal, 'sourceOrdinal' => $sourceOrdinal];
            }
        }
        ksort($placed);

        return array_values($placed);
    }
}
