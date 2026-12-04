<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Utils\PathNormalizer;
use App\MetadataProvider\Models\TvdbId;

/** Reads external ids from the title folder, using the same spellings when removing them. */
final class FolderIdParser
{
    private const string TOKEN_PATTERN = '~(?|\{(tvdb|tmdb)-(\d+)\}|\{(imdb)-(tt\d+)\}|\[(tvdb|tmdb)id[-=](\d+)\]|\[(imdb)id[-=](tt\d+)\])~i';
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
            $value = strtolower($match[2]);
            $digits = ltrim($type === 'imdb' ? substr($value, 2) : $value, '0');
            if ($digits === '' || strlen($digits) > self::MAX_EXTERNAL_ID_DIGITS) {
                continue;
            }
            if ($type === 'imdb') {
                $ids['imdb'] = $value;
            } elseif ($type === 'tvdb') {
                $ids['tvdb'] = TvdbId::of($digits);
            } else {
                $ids['tmdb'] = (int) $digits;
            }
        }
        return $ids;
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
