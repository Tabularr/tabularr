<?php

declare(strict_types=1);

namespace App\Library\Release;

/**
 * The key that matches two spellings of one release quality.
 *
 * Sonarr names a disc remux `Bluray-1080p Remux` and Radarr names it `Remux-1080p`, so both key
 * to `remux-1080p`. {@see ReleaseFactsParser} writes the first spelling.
 */
final class ReleaseQualityKey
{
    /** The quality name lowercased and trimmed, with a `bluray-<res> remux` name keyed as `remux-<res>`. */
    public static function forName(string $qualityName): string
    {
        $name = strtolower(trim($qualityName));
        return preg_replace('/^bluray-(\d+p) remux$/', 'remux-$1', $name) ?? $name;
    }
}
