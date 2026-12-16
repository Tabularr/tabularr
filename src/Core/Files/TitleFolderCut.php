<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\MountMapResolver;

/**
 * Cuts the title in a title folder's name, for the Shorten the Title Folder option of Shorten
 * Long Paths for Windows, which cuts it until a path fits, and for the Shorten Long Titles option
 * of the tasks that rename title folders, which cuts it to a most number of characters. It is
 * pure and never touches the disk.
 *
 * A title folder's name is its title followed by the year and the tags in brackets or braces,
 * or an ID tag in parentheses, as `A Journey Through Another World (2024) {tvdb-442839}`, and only
 * the title is cut, after a whole word with three dots, the way {@see WholeWordCut} cuts the title
 * in a file name. The year and every tag stay whole, because Sonarr, Radarr, and the media servers
 * read the ID tag. With nothing after the title, the cut has no three dots, because Windows keeps no
 * folder name that ends in a dot or a space.
 */
final class TitleFolderCut
{
    /**
     * An ID tag in parentheses, such as `(tmdbid-603)`, which Jellyfin 12 reads as it reads one in
     * brackets. Other text in parentheses, such as `(Uncut)`, is part of the title.
     */
    public const string ID_TAG_IN_PARENTHESES = '\((?i:tvdb|tmdb|imdb|tvmaze|anidb|anilist)(?i:id)?[-=](?i:tt)?\d+\)';

    /** A year in parentheses, a tag in brackets or braces, or an ID tag in parentheses, which no cut touches. */
    private const string KEPT_PART = '(?:\(\d{4}\)|\[[^\[\]]*\]|\{[^{}]*\}|' . self::ID_TAG_IN_PARENTHESES . ')';

    /** The year and the tags at the end of a folder's name. */
    private const string TAIL = '/^(.*?)((?:\s*' . self::KEPT_PART . ')+)\s*$/u';

    /**
     * The folder's title and what follows it, the year and the tags with the space before them,
     * or the whole name with nothing after it when no year or tag ends the name.
     *
     * @return array{string, string}
     */
    public static function split(string $folderName): array
    {
        if (preg_match(self::TAIL, $folderName, $match) !== 1 || trim($match[1]) === '') {
            return [$folderName, ''];
        }

        return [rtrim($match[1]), $match[2]];
    }

    /**
     * The folder's name in three parts: the year and tags that open it, its title, and everything
     * from the first year or tag after the title on. A name such as `Movie (2019) - Bluray-1080p`
     * keeps what follows its year in the last part, and so does the space before that part.
     *
     * A title that holds braces or brackets, as `Case Files {Rail Zeppelin} Grace note`, would end
     * at its first brace, so `$managerTitles`, the title the media manager holds in each way a
     * folder's name can write it, says where it ends when the name starts with one of them.
     *
     * @param list<string> $managerTitles
     * @return array{string, string, string}
     */
    public static function parts(string $folderName, array $managerTitles = []): array
    {
        $start = preg_match('/^(?:\s*' . self::KEPT_PART . ')+\s*/u', $folderName, $opening) === 1 ? strlen($opening[0]) : 0;
        $known = self::managerTitleAt($folderName, $start, $managerTitles);
        if ($known !== null) {
            return [substr($folderName, 0, $start), $known, substr($folderName, $start + strlen($known))];
        }
        $end = preg_match('/' . self::KEPT_PART . '/u', $folderName, $next, PREG_OFFSET_CAPTURE, $start) === 1 ? $next[0][1] : strlen($folderName);
        $title = rtrim(substr($folderName, $start, $end - $start));

        return [substr($folderName, 0, $start), $title, substr($folderName, $start + strlen($title))];
    }

    /**
     * The first of the media manager's titles that the folder's name holds at byte `$start`,
     * followed by the end of the name or a space, or null when none is there or the titles hold no
     * brace or bracket. A title with neither is found by the tags alone, which keeps a year that
     * ends a title, as `Doctor Who (2005)`, whole.
     *
     * @param list<string> $managerTitles
     */
    private static function managerTitleAt(string $folderName, int $start, array $managerTitles): ?string
    {
        foreach ($managerTitles as $written) {
            $written = trim($written);
            if ($written === '' || strpbrk($written, '{}[]') === false || substr_compare($folderName, $written, $start, strlen($written)) !== 0) {
                continue;
            }
            $after = substr($folderName, $start + strlen($written), 1);
            if ($after === '' || ctype_space($after)) {
                return $written;
            }
        }

        return null;
    }

    /**
     * The title cut so that it has at most `$most` characters, its three dots included, a
     * character being what a reader sees as one, or the title as it is when it has no more. The
     * cut ends after a whole word, and after a whole character in a title that is one word or whose
     * first word is already longer, and never inside braces or brackets, so it keeps or drops a
     * group such as `{Rail Zeppelin}` whole. `$endsName` says that nothing follows the title in the
     * folder's name, and such a cut has no three dots, because Windows keeps no folder name that
     * ends in a dot.
     */
    public static function toMostCharacters(string $title, int $most, bool $endsName): string
    {
        if (WholeWordCut::characters($title) <= $most) {
            return $title;
        }
        foreach ([WholeWordCut::wordEnds($title)[0], WholeWordCut::characterEnds($title)] as $ends) {
            for ($kept = count($ends) - 1; $kept >= 1; $kept--) {
                $cut = WholeWordCut::keep($title, $ends, $kept);
                if ($cut !== '...' && WholeWordCut::characters($cut) <= $most && self::closesEveryGroup($cut)) {
                    return $endsName ? WholeWordCut::keptWords($cut) : $cut;
                }
            }
        }

        return $title;
    }

    /** Whether every brace and bracket the text opens is closed in it. */
    private static function closesEveryGroup(string $text): bool
    {
        return substr_count($text, '{') === substr_count($text, '}') && substr_count($text, '[') === substr_count($text, ']');
    }

    /**
     * The folder's name with its title cut after the most whole words that make it at least
     * `$loss` UTF-16 units shorter, as Windows counts a path, while the title keeps at least
     * `$floor` characters, or null when no such cut exists. A name that ends in its title gets no
     * three dots, as {@see toMostCharacters()} says.
     */
    public static function cut(string $folderName, int $loss, int $floor): ?string
    {
        [$title, $tail] = self::split($folderName);
        if ($loss < 1) {
            return null;
        }
        [$ends] = WholeWordCut::wordEnds($title);
        $length = MountMapResolver::utf16Length($folderName);
        $fewest = WholeWordCut::fewestWords($title, $ends, $floor);
        for ($words = count($ends) - 1; $words >= $fewest && $words >= 1; $words--) {
            $cut = WholeWordCut::keep($title, $ends, $words);
            $candidate = $tail === '' ? WholeWordCut::keptWords($cut) : $cut . $tail;
            if ($length - MountMapResolver::utf16Length($candidate) >= $loss) {
                return $candidate;
            }
        }

        return null;
    }
}
