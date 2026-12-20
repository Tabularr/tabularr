<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * Writes another season and episode number over the one in a file name and leaves the rest of the
 * name as it is.
 *
 * The notations are those {@see \App\Library\Scanner\EpisodeParser} reads, in its order, so the
 * number written over is the one the parse read. It keeps its spelling: the letters and their
 * case, the width of the digits, and how a range is joined. A name whose number does not read as
 * the episodes given is refused.
 */
final class EpisodeNumberRewriter
{
    /** `S01E02`, `S01E02-E03`, and `S01E02-03`. */
    private const string SEASON_AND_EPISODE = '/(?<s>S)(?<season>\d{1,4})(?<e>E)(?<first>\d{1,4})(?<rest>(?:(?:-E?|E)\d{1,4})*)/i';

    /** `1x02`, whose season is never a resolution's width. */
    private const string SEASON_X_EPISODE = '/(?<![\dx])(?<season>\d{1,2})(?<x>x)(?<first>\d{1,3})(?<rest>(?:-\d{1,2}x\d{1,3})*)(?![\dx])/i';

    /** `E02` and `Ep02`, whose season is the folder's. */
    private const string EPISODE_ONLY = '/\b(?<e>Ep?)(?<first>\d{1,3})\b/i';

    /** ` - 02 `, whose season is the folder's. */
    private const string BARE_EPISODE = '/(?<= - )(?<first>\d{1,2})(?=\s|$)/';

    /** An absolute number right after the block, as in `S01E02 - 015`. */
    private const string ABSOLUTE = '/^(?<join>\s+-\s)(?<start>\d{3})(?:-(?<end>\d{3}))?(?=\s|$)/';

    /** The longest range two joined numbers are read as, which is the parser's own cap. */
    private const int MAX_RANGE = 100;

    /** Whether two file names hold other season and episode numbers, as S02E05 and S02E06 do. A name with none of them changes none. */
    public static function changesNumber(string $name, string $newName): bool
    {
        $numbers = static function (string $of): array {
            $found = preg_match(self::SEASON_AND_EPISODE, $of, $read) === 1 || preg_match(self::SEASON_X_EPISODE, $of, $read) === 1;

            return $found ? [(int) $read['season'], ...self::read($read['first'], $read['rest'])] : [];
        };
        $before = $numbers($name);
        $after = $numbers($newName);

        return $before !== [] && $after !== [] && $before !== $after;
    }

    /**
     * The name with the new number, or null when it does not hold the old one in a spelling that
     * can be written over.
     *
     * @param non-empty-list<int> $from The episodes the name holds, in order.
     * @param non-empty-list<int> $to Consecutive numbers.
     * @param list<int> $absolute The new absolute numbers, empty to leave what the name says.
     */
    public static function rewrite(string $name, int $fromSeason, array $from, int $toSeason, array $to, array $absolute = []): ?string
    {
        $dot = strrpos($name, '.');
        $stem = $dot !== false && $dot > 0 ? substr($name, 0, $dot) : $name;
        foreach ([self::SEASON_AND_EPISODE, self::SEASON_X_EPISODE, self::EPISODE_ONLY, self::BARE_EPISODE] as $pattern) {
            if (preg_match($pattern, $stem, $match, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $read = array_map(static fn(array $group): string => $group[0], $match);
            $season = $read['season'] ?? '';
            if (self::read($read['first'], $read['rest'] ?? '') !== $from || ($season !== '' && (int) $season !== $fromSeason)) {
                return null;
            }
            $block = self::block($read, $toSeason, $to);
            if ($block === null) {
                return null;
            }
            $offset = $match[0][1];

            return substr($stem, 0, $offset)
                . $block
                . self::withAbsolute(substr($stem, $offset + strlen($read[0])), $absolute)
                . substr($name, strlen($stem));
        }

        return null;
    }

    /**
     * The new block in the old one's spelling. The notations without `SxxExx` hold one episode, so
     * a range cannot be written in them.
     *
     * @param array<array-key, string> $read
     * @param non-empty-list<int> $to
     */
    private static function block(array $read, int $toSeason, array $to): ?string
    {
        $episode = self::number($to[0], $read['first']);
        if (isset($read['s'])) {
            return $read['s'] . self::number($toSeason, $read['season']) . $read['e'] . $episode . self::range($to, $read);
        }
        if (count($to) > 1) {
            return null;
        }

        return isset($read['x']) ? self::number($toSeason, $read['season']) . $read['x'] . $episode : ($read['e'] ?? '') . $episode;
    }

    /**
     * What follows the first episode: nothing, or the last one joined as the name joined its own.
     *
     * @param non-empty-list<int> $to
     * @param array<array-key, string> $read
     */
    private static function range(array $to, array $read): string
    {
        if (count($to) === 1) {
            return '';
        }
        $joined = preg_match('/^-E?/i', $read['rest'], $join) === 1 ? $join[0] : '-' . $read['e'];

        return $joined . self::number($to[count($to) - 1], $read['first']);
    }

    /**
     * The episodes a block holds: its first number and those after it, where one number after a
     * hyphen ends a range.
     *
     * @return list<int>
     */
    private static function read(string $first, string $rest): array
    {
        preg_match_all('/(?<join>-?)(?:\d{1,2}x|E)?(?<number>\d{1,4})/i', $rest, $more, PREG_SET_ORDER);
        $start = (int) $first;
        $end = (int) ($more[0]['number'] ?? 0);
        if (count($more) === 1 && $more[0]['join'] === '-' && $end > $start && $end - $start < self::MAX_RANGE) {
            return range($start, $end);
        }

        return [$start, ...array_map(static fn(array $next): int => (int) $next['number'], $more)];
    }

    /** @param list<int> $absolute */
    private static function withAbsolute(string $tail, array $absolute): string
    {
        if ($absolute === [] || preg_match(self::ABSOLUTE, $tail, $match) !== 1) {
            return $tail;
        }
        $last = $absolute[count($absolute) - 1];

        return $match['join']
            . sprintf('%03d', $absolute[0])
            . ($last > $absolute[0] ? sprintf('-%03d', $last) : '')
            . substr($tail, strlen($match[0]));
    }

    /** A number as wide as the one it takes the place of. */
    private static function number(int $number, string $like): string
    {
        return str_pad((string) $number, strlen($like), '0', STR_PAD_LEFT);
    }
}
