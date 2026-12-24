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
 *
 * A name that holds no year in parentheses may hold one written with a replacement character, as
 * `A Journey Through Another World _2024_ {tvdb-442839}`, which Replace Special Characters writes
 * when "(" and ")" are among its extra characters. Such a year is kept as one in parentheses is,
 * when the same text stands on both sides of its four digits and it stands where the naming puts
 * the year, after the title with nothing but tags after it. A number in the title that only looks
 * like a year, such as the 2049 of `Blade Runner 2049 _2017_` or of `Blade Runner 2049 2017`, stays
 * part of the title.
 *
 * The separator a naming puts between the title and the year belongs to the title, so a cut drops it,
 * and the replacement around the year belongs to the year. Where the separator is the replacement
 * too, as in `Starship!__2026__{tvdb-1}` from `Starship!_(2026)_{tvdb-1}`, the text on each side of
 * the year is one text twice, and its first half is the separator. A replacement of two equal
 * characters whose naming has no separator reads the same, so such a year keeps half of it, unless a
 * space beside it, the end of the name, or two tags with nothing between them says that no separator
 * stands there.
 *
 * A digit as the replacement, or a blank one with no space before the year, joins the year to the
 * title, as `Eighty Six2021` or `Eighty Six020210`, and a name whose naming writes no year holds a
 * number that only looks like one, as `Wonder Woman 1984 {tmdb-464052}`. The name alone cannot tell
 * these apart, so a caller that knows the title's year in the library passes it, and the cut then
 * keeps that year, with the replacement on both sides of it, where it ends the title, and reads any
 * other number as title text. Without a year from the library, a name whose naming writes no year
 * keeps its title's last number as it keeps a year, which a cut never takes away.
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

    /** A year in parentheses anywhere in a name, which makes it the name's year. */
    private const string YEAR_IN_PARENTHESES = '/\(\d{4}\)/';

    /** A tag that the next tag follows with nothing between them, so the naming has no separator. */
    private const string TAG_THEN_TAG = '/^' . self::KEPT_PART . self::KEPT_PART . '/u';

    /** The third dot of a cut's three dots, which belongs to them and so opens no year. */
    private const string NOT_THE_LAST_DOT_OF_A_CUT = '(?!(?<=[^.]\.\.)\.)';

    /**
     * The dots that a dot replacement leaves before a year that ends the name, as in ` .2024` or
     * `_.2024`, because Windows keeps no dot at the end of a folder's name and so the year has none
     * after it. Beside a separator that is no space, only the last dot is the year's.
     */
    private const string DOT_BEFORE_A_LAST_YEAR = '(?:(?<=\s)\.+|(?<=[^\p{L}\p{N}\s])' . self::NOT_THE_LAST_DOT_OF_A_CUT . '\.)';

    /**
     * A year written with a replacement character: four digits with the same text on both sides,
     * such as `_2024_`, `-2024-`, or `x2024x`, a text that holds no digit and no space; a year that
     * only {@see DOT_BEFORE_A_LAST_YEAR} stands before; or a year from 1800 to 2199 that stands
     * alone, as a space or a blank replacement writes it.
     */
    private const string REPLACED_YEAR = '(?:' . self::NOT_THE_LAST_DOT_OF_A_CUT . '([^\p{N}\s]+?)\d{4}\g{-1}|' . self::DOT_BEFORE_A_LAST_YEAR . '\d{4}(?![\p{N}.])|(?<![\p{L}\p{N}])(?:1[89]|2[01])\d{2}(?!\p{N}))';

    /**
     * A title that ends in a year written with a replacement character, and the signs that part it
     * from the tags after it. A number that the three dots of a cut follow is the end of a title
     * cut before, as `Gintama the Movie 2026...`, and no year.
     */
    private const string TITLE_WITH_REPLACED_YEAR = '/^(.*?)\s*' . self::REPLACED_YEAR . '(?![^\p{L}\p{N}]*\.\.\.)[^\p{L}\p{N}]*$/u';

    /**
     * The folder's name in three parts: the year and tags that open it, its title, and everything
     * from the first year or tag after the title on. A name such as `Movie (2019) - Bluray-1080p`
     * keeps what follows its year in the last part, and so does the space before that part, and so
     * does a name whose tags stand apart with dashes or underscores. Both cuts work from these
     * parts, so they read a name the same way.
     *
     * A title that holds braces or brackets, as `Case Files {Rail Zeppelin} Grace note`, would end
     * at its first brace, so `$managerTitles`, the title the media manager holds in each way a
     * folder's name can write it, says where it ends when the name starts with one of them.
     *
     * `$years` are the title's years in the library. When the name holds no year in parentheses, a
     * year of them that ends the title is the name's year, and no other number is.
     *
     * @param list<string> $managerTitles
     * @param list<int> $years
     * @return array{string, string, string}
     */
    public static function parts(string $folderName, array $managerTitles = [], array $years = []): array
    {
        $start = preg_match('/^(?:\s*' . self::KEPT_PART . ')+\s*/u', $folderName, $opening) === 1 ? strlen($opening[0]) : 0;
        $known = self::managerTitleAt($folderName, $start, $managerTitles);
        if ($known !== null) {
            return [substr($folderName, 0, $start), $known, substr($folderName, $start + strlen($known))];
        }
        $end = preg_match('/' . self::KEPT_PART . '/u', $folderName, $next, PREG_OFFSET_CAPTURE, $start) === 1 ? $next[0][1] : strlen($folderName);
        $title = rtrim(substr($folderName, $start, $end - $start));
        $tags = substr($folderName, $start + strlen($title));
        if ($years !== [] && preg_match(self::YEAR_IN_PARENTHESES, $folderName) !== 1) {
            $title = self::beforeKnownYear($title, $years, $tags) ?? $title;
        } elseif (self::hasReplacedYear($folderName) && preg_match(self::TITLE_WITH_REPLACED_YEAR, $title, $year) === 1 && trim($year[1]) !== '') {
            $before = rtrim($year[1]);
            $title = substr($title, 0, strlen($before) + self::separatorIn($year[2] ?? '', $before, substr($title, strlen($before)), $tags));
        }

        return [substr($folderName, 0, $start), $title, substr($folderName, $start + strlen($title))];
    }

    /**
     * The text of the folder's name at byte `$start` that is one of the media manager's titles, in
     * any case, followed by the end of the name or a space, or null when none is there or the
     * titles hold no brace or bracket. The case may differ, because a folder named before the
     * media manager changed a title's case keeps its own, and the text is the folder's own, so the
     * name keeps its case. A title with neither a brace nor a bracket is found by the tags alone,
     * which keeps a year that ends a title, as `Doctor Who (2005)`, whole.
     *
     * @param list<string> $managerTitles
     */
    private static function managerTitleAt(string $folderName, int $start, array $managerTitles): ?string
    {
        foreach ($managerTitles as $written) {
            $written = trim($written);
            if ($written === '' || strpbrk($written, '{}[]') === false) {
                continue;
            }
            $found = substr($folderName, $start, strlen($written));
            if (mb_strtolower($found, 'UTF-8') !== mb_strtolower($written, 'UTF-8')) {
                continue;
            }
            $after = substr($folderName, $start + strlen($written), 1);
            if ($after === '' || ctype_space($after)) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The title without the year of `$years` that ends it, or null when none does. The year ends
     * the title when nothing but signs follows its four digits, or when the text that follows them
     * stands before them too, as the replacement of both parentheses does, digits and letters
     * included, as `x2021x` or `020210`, with only signs after it, as the separator before the tags
     * such as the last `_` of `_x2021x_`. A number the three dots of a cut follow is where a title
     * was cut, and no year. A title the year would leave empty is only that number, so it stays the
     * title. `$tags` is what follows the title in the folder's name.
     *
     * @param list<int> $years
     */
    private static function beforeKnownYear(string $title, array $years, string $tags): ?string
    {
        $best = null;
        foreach ($years as $year) {
            if ($year < 1000 || $year > 9999) {
                continue;
            }
            preg_match_all('/(?=' . $year . ')/', $title, $found, PREG_OFFSET_CAPTURE);
            foreach (array_reverse(array_column($found[0], 1)) as $at) {
                $before = self::beforeYearAt($title, $at, $tags);
                if ($before === false) {
                    continue;
                }
                if ($before !== null && ($best === null || strlen($before) > strlen($best))) {
                    $best = $before;
                }
                break;
            }
        }

        return $best;
    }

    /**
     * The title before the year whose four digits stand at byte `$at`, null when the year would
     * leave nothing before it, or false when no year stands there.
     */
    private static function beforeYearAt(string $title, int $at, string $tags): string|false|null
    {
        $closing = substr($title, $at + 4);
        if (str_starts_with($closing, '...')) {
            return false;
        }
        $opening = null;
        // The longest text after the digits that also stands before them, with only signs after it.
        for ($length = strlen($closing); $length >= 1 && $opening === null; $length--) {
            $replacement = substr($closing, 0, $length);
            $separator = substr($closing, $length);
            if (preg_match('/\s/u', $replacement) !== 1 && mb_check_encoding($replacement, 'UTF-8')
                && preg_match('/^[^\p{L}\p{N}]*$/u', $separator) === 1
                && $at >= $length && substr($title, $at - $length, $length) === $replacement) {
                $opening = $at - $length;
                $opening += self::separatorIn($replacement, substr($title, 0, $opening), substr($title, $opening), $tags);
            }
        }
        if ($opening === null) {
            if (preg_match('/^[^\p{L}\p{N}]*$/u', $closing) !== 1) {
                return false;
            }
            $dots = $closing === '' && preg_match('/' . self::DOT_BEFORE_A_LAST_YEAR . '$/u', substr($title, 0, $at), $dot) === 1 ? strlen($dot[0]) : 0;
            $opening = $at - $dots;
        }
        $before = rtrim(substr($title, 0, $opening));

        return trim($before) !== '' ? $before : null;
    }

    /**
     * How many bytes of `$sides`, the text that stands on both sides of the year, are the separator
     * that the naming puts before the year: its first half when it is one text twice, because the
     * separator is the replacement too, and none otherwise. `$before` is the title before `$year`,
     * the year with that text on both sides, and `$tags` is what follows the year. The naming has no
     * such separator where a space stands before the year or after it, where the year ends the name,
     * where more signs follow it, where two tags stand with nothing between them, or where the three
     * dots of a cut, which dropped the separator, stand before the year.
     */
    private static function separatorIn(string $sides, string $before, string $year, string $tags): int
    {
        $half = intdiv(strlen($sides), 2);
        if ($half === 0 || substr($sides, 0, $half) . substr($sides, 0, $half) !== $sides || !str_starts_with($year, $sides)) {
            return 0;
        }
        $touchesTheTag = strlen($year) === 2 * strlen($sides) + 4 && $tags !== '' && !ctype_space($tags[0]);

        return $touchesTheTag && $before !== '' && !str_ends_with($before, '...') && preg_match(self::TAG_THEN_TAG, $tags) !== 1 ? $half : 0;
    }

    /**
     * Whether a year written with a replacement character can be the name's year, which it can when
     * the name holds no year in parentheses and holds such a year at all.
     */
    private static function hasReplacedYear(string $folderName): bool
    {
        return preg_match(self::YEAR_IN_PARENTHESES, $folderName) !== 1
            && preg_match('/' . self::REPLACED_YEAR . '/u', $folderName) === 1;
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
     * three dots, as {@see toMostCharacters()} says. `$years` are the title's years in the library,
     * which {@see parts()} reads the name's year by.
     *
     * @param list<int> $years
     */
    public static function cut(string $folderName, int $loss, int $floor, array $years = []): ?string
    {
        [$before, $title, $after] = self::parts($folderName, [], $years);
        if ($loss < 1 || $title === '') {
            return null;
        }
        [$ends] = WholeWordCut::wordEnds($title);
        $length = MountMapResolver::utf16Length($folderName);
        $fewest = WholeWordCut::fewestWords($title, $ends, $floor);
        for ($words = count($ends) - 1; $words >= $fewest && $words >= 1; $words--) {
            $cut = WholeWordCut::keep($title, $ends, $words);
            $candidate = trim($after) === '' ? $before . WholeWordCut::keptWords($cut) : $before . $cut . $after;
            if ($length - MountMapResolver::utf16Length($candidate) >= $loss) {
                return $candidate;
            }
        }

        return null;
    }
}
