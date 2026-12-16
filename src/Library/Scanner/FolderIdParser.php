<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Utils\PathNormalizer;
use App\MetadataProvider\Models\TvdbId;

/** Reads external ids from the title folder, using the same spellings when removing them. */
final class FolderIdParser
{
    private const string TOKEN_PATTERN = '~(?|\{(tvdb|tmdb)-(\d+)\}|\{(imdb)-(tt\d+)\}|\[(tvdb|tmdb)id[-=](\d+)\]|\[(imdb)id[-=](tt\d+)\])~i';

    /**
     * An ID tag in any spelling a media server reads: with or without `id` after the provider,
     * with either separator, in braces, brackets, or parentheses.
     */
    private const string ANY_TAG_PATTERN = '~(?|\{(tvdb|tmdb)(?:id)?[-=](\d+)\}|\[(tvdb|tmdb)(?:id)?[-=](\d+)\]|\((tvdb|tmdb)(?:id)?[-=](\d+)\)|\{(imdb)(?:id)?[-=](tt\d+)\}|\[(imdb)(?:id)?[-=](tt\d+)\]|\((imdb)(?:id)?[-=](tt\d+)\))~i';

    private const int MAX_EXTERNAL_ID_DIGITS = 12;

    /**
     * Reads each provider's first token from the final path component.
     *
     * A TheTVDB token whose number TheTVDB never issued is no TheTVDB id, because a Sonarr that
     * serves another source's data names the folder by a stand-in of its own, as {@see TvdbId} says.
     *
     * @return array{tvdb: ?int, tmdb: ?int, imdb: ?string}
     */
    public static function parse(string $titlePath): array
    {
        $folder = basename(PathNormalizer::normalize($titlePath));
        preg_match_all(self::TOKEN_PATTERN, $folder, $matches, PREG_SET_ORDER);
        $ids = ['tvdb' => null, 'tmdb' => null, 'imdb' => null];
        $seen = [];
        foreach ($matches as $match) {
            if (!isset($match[1], $match[2])) {
                continue;
            }
            $type = strtolower($match[1]);
            if (isset($seen[$type])) {
                continue;
            }
            $seen[$type] = true;
            $id = self::idOf($type, $match[2]);
            if ($type === 'imdb') {
                $ids['imdb'] = is_string($id) ? $id : null;
            } elseif ($type === 'tvdb') {
                $ids['tvdb'] = is_int($id) ? $id : null;
            } else {
                $ids['tmdb'] = is_int($id) ? $id : null;
            }
        }
        return $ids;
    }

    /**
     * The text before the number of each ID tag in the final path component, in lowercase, such
     * as `{tmdb-` for `{tmdb-603}` and `[tmdbid=` for `[tmdbid=603]`, in the order the name holds
     * them. A media server reads some spellings and not others, and its connection type lists
     * the ones it reads the same way, so this reads more spellings than {@see parse()} does. A tag whose number is no ID, such as a TheTVDB number
     * TheTVDB never issued, gives none, because no media server finds a work by it.
     *
     * @return list<string>
     */
    public static function tagPrefixes(string $titlePath): array
    {
        $folder = basename(PathNormalizer::normalize($titlePath));
        preg_match_all(self::ANY_TAG_PATTERN, $folder, $matches, PREG_SET_ORDER);
        $prefixes = [];
        foreach ($matches as $match) {
            if (isset($match[1], $match[2]) && self::idOf(strtolower($match[1]), $match[2]) !== null) {
                $prefixes[] = strtolower(substr($match[0], 0, strlen($match[0]) - strlen($match[2]) - 1));
            }
        }

        return $prefixes;
    }

    /** The ID a tag of `$type` holds as `$value`, or null when the number is none an ID can be. */
    private static function idOf(string $type, string $value): int|string|null
    {
        $value = strtolower($value);
        $digits = ltrim($type === 'imdb' ? substr($value, 2) : $value, '0');
        if ($digits === '' || strlen($digits) > self::MAX_EXTERNAL_ID_DIGITS) {
            return null;
        }

        return match ($type) {
            'imdb'  => $value,
            'tvdb'  => TvdbId::of($digits),
            default => (int) $digits,
        };
    }

    /** Whether the final path component carries a TVDB, TMDB or IMDb id that {@see parse()} reads. */
    public static function carriesId(string $titlePath): bool
    {
        return array_filter(self::parse($titlePath), static fn(int|string|null $id): bool => $id !== null) !== [];
    }

    /**
     * Whether a name holds a TVDB, TMDB, or IMDb token in the form a folder name gives it, such as
     * `{tmdb-413576}` or `[imdbid-tt0111161]`, whatever its number, which only a name a server
     * took from the raw folder holds.
     */
    public static function holdsToken(string $name): bool
    {
        return preg_match(self::TOKEN_PATTERN, $name) === 1;
    }

    /** Removes recognized tokens, including numeric ids refused for their length or value. */
    public static function stripTokens(string $folderName): string
    {
        return preg_replace(self::TOKEN_PATTERN, ' ', $folderName) ?? $folderName;
    }
}
