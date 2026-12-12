<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

/**
 * Whether an episode title agrees with the title Sonarr gives the episode, by Rename in Sonarr's
 * comparison: letter case, punctuation, colons, and spacing aside, because Sonarr's own naming writes
 * a colon as a spaced dash or a dash between dots, and a title that is the start of Sonarr's agrees,
 * with a "..." at its end or none, because Sonarr and Tabularr both cut a long title.
 */
final class SonarrTitleAgreement
{
    public static function agrees(string $title, string $sonarrTitle): bool
    {
        $own = self::folded(preg_replace('/(?:\.\.\.|\x{2026})\s*$/u', '', $title) ?? $title);
        $sonarrs = self::folded($sonarrTitle);

        return $own !== '' && $sonarrs !== '' && str_starts_with($sonarrs, $own);
    }

    /** The title's letters and digits in lower case, every other character left out. */
    private static function folded(string $title): string
    {
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $title) ?? '');
    }
}
