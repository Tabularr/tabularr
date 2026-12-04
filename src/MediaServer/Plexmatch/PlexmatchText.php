<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/**
 * What the app writes into a `.plexmatch`.
 *
 * The file holds episode lines alone, because a title or an id in it would change what Plex
 * matches the series to. Plex skips a line that begins with `#`, so the comment is for people, and
 * the hash of the whole file says whether it is still the app's.
 */
final class PlexmatchText
{
    public const string FILE_NAME = '.plexmatch';

    /** What an emptied file holds. A scan that reads it undoes the lines before it. */
    public const string EMPTY = '';

    private const string COMMENT = '# Written by Tabularr. Changes made here are kept, and Tabularr then leaves the file alone.';

    /** @param list<PlexmatchLine> $lines */
    public static function of(array $lines): string
    {
        return implode("\n", [self::COMMENT, ...array_map(static fn(PlexmatchLine $line): string => $line->text(), $lines)]) . "\n";
    }

    public static function hash(string $contents): string
    {
        return hash('sha256', $contents);
    }
}
