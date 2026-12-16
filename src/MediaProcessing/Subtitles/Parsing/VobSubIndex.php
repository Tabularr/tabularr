<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Parsing;

/**
 * How many pictures each language of a VobSub `.idx` index names, in the order of the index.
 *
 * An index opens each language with an `id:` line and names each picture of it on a `timestamp:`
 * line. mkvmerge makes one track for each language that has a picture and none for a language
 * without one, so the list leaves such a language out and stands beside mkvmerge's own list.
 */
final class VobSubIndex
{
    /** @return list<int> */
    public static function pictureCounts(string $idx): array
    {
        $counts = [];
        $language = -1;
        foreach (preg_split('/\r\n|\r|\n/', $idx) ?: [] as $line) {
            if (str_starts_with($line, 'id:')) {
                $counts[++$language] = 0;
            } elseif (str_starts_with($line, 'timestamp:')) {
                // A picture before the first language belongs to a language the index does not name.
                $language = max(0, $language);
                $counts[$language] = ($counts[$language] ?? 0) + 1;
            }
        }

        return array_values(array_filter($counts, static fn(int $count): bool => $count > 0));
    }
}
