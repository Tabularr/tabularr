<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * The codes of the ASS override tags in a cue, such as `{\pos(320,50)}`, which a player reads as
 * instructions and never shows. A rule that writes a space between words, as after a comma or
 * before a parenthesis, passes its pattern through {@see skipping()}, because a space it wrote
 * inside a code, as in `{\pos (320,50)}` or `{\t (0,500, \frz360)}`, would change what the code
 * tells the player.
 */
final class OverrideCodes
{
    /**
     * An override block a player hides whole, or the codes of an override tag that nothing
     * closes, which end at the first space, as {@see HalfWrittenTags} reads them.
     */
    private const string CODES = '\{[^{}]*\}|\{\\\\[^\s{}]*';

    /**
     * The pattern made to match nothing inside an override block or the codes of an override tag
     * nothing closes, and everything else as before. Its delimiter and flags stay, and its groups
     * keep their numbers, so its replacement needs no change.
     */
    public static function skipping(string $pattern): string
    {
        $delimiter = $pattern[0];
        $end = (int) strrpos($pattern, $delimiter);

        return $delimiter . '(?:' . self::CODES . ')(*SKIP)(*FAIL)|(?:' . substr($pattern, 1, $end - 1) . ')' . substr($pattern, $end);
    }
}
