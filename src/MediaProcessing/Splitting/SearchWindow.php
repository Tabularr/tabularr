<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * The FFmpeg filters that keep the pictures of one search window and leave out those read before it,
 * so {@see BlackScreenDetector} and {@see FaintCutDetector} can be sought to an earlier keyframe and
 * still answer for the window alone.
 */
final class SearchWindow
{
    private function __construct() {}

    /**
     * The first filters of the chain, or none when FFmpeg is sought to the window itself. The times
     * are seconds from the start of the file, and `trim` counts from the seek.
     *
     * @return list<string>
     */
    public static function filters(float $start, ?float $end, float $sought): array
    {
        if ($start - $sought <= 0.0) {
            return [];
        }

        return [sprintf('trim=start=%.6F', $start - $sought) . ($end === null ? '' : sprintf(':end=%.6F', $end - $sought))];
    }
}
