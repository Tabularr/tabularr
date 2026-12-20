<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * The code a person reads for an episode, a run of episodes, a season, a special, or an absolute
 * number, as "S01E02", "S01E01-E02", "S01", "S00E05", and "#12". Every page, report, and message
 * that names an episode by its numbers writes the code here, so a double episode reads the same
 * everywhere. Numbers keep at least two digits and take more when they need them, as "S01E1001".
 *
 * A code another program reads is that program's format, and it is a named method here with the
 * program it serves, so a change to how Tabularr shows a code never changes what that program
 * reads: {@see plexmatch()} for a `.plexmatch` line, {@see releaseSeasons()} for the season run of
 * a release name, and {@see fileNameParts()} for the parts of a name a split writes, which keep
 * the width the source name gave its episode numbers.
 *
 * Reading a code out of a name is `EpisodeParser`'s job, and this class only writes. JavaScript
 * writes the standard code through `app/episode-ordinal`, and both read the cases in
 * `tests/Fixtures/episode-codes.json`. `EpisodeCodeMustUseAuthorityRule` refuses a code built by
 * hand anywhere else in `src/`.
 */
final class EpisodeCode
{
    /** The styles of the media table's Episode column, by the key a column style stores. */
    public const array STYLES = ['standard', 'dotted', 'dash', 'x_padded', 'x_plain', 'numeric'];

    /** One episode, as "S01E02". */
    public static function episode(int $season, int $episode): string
    {
        return self::season($season) . self::number($episode);
    }

    /** A special, which is an episode of season 0, as "S00E05". */
    public static function special(int $episode): string
    {
        return self::episode(0, $episode);
    }

    /**
     * The episodes from `$first` to `$last` of one season, as "S01E01-E02", or "S01E01" when they
     * are one episode. Without a season, as for a file that names none, it is "E01-E02".
     */
    public static function range(?int $season, int $first, int $last): string
    {
        $code = ($season === null ? '' : self::season($season)) . self::number(min($first, $last));

        return $last === $first ? $code : $code . '-' . self::number(max($first, $last));
    }

    /**
     * The episodes a file holds, as {@see range()} writes them from the first to the last, or an
     * empty string for none.
     *
     * @param list<int> $episodes
     */
    public static function ofEpisodes(?int $season, array $episodes): string
    {
        return $episodes === [] ? '' : self::range($season, min($episodes), max($episodes));
    }

    /** A season, as "S01". */
    public static function season(int $season): string
    {
        return 'S' . self::twoDigits($season);
    }

    /** An episode without its season, as "E05", where the season stands elsewhere. */
    public static function episodeOnly(int $episode): string
    {
        return self::number($episode);
    }

    /** An absolute number, as "#12", which an order that counts every episode once gives. */
    public static function absolute(int $number): string
    {
        return '#' . $number;
    }

    /**
     * An episode in a style of the media table's Episode column: `dotted` "S01.E01", `dash`
     * "S01 - E01", `x_padded` "01 x 01", `x_plain` "1 x 1", `numeric` "1.01", and "S01E01" for
     * `standard` and any other style.
     */
    public static function styled(int $season, int $episode, string $style): string
    {
        return match ($style) {
            'dotted' => self::season($season) . '.' . self::number($episode),
            'dash' => self::season($season) . ' - ' . self::number($episode),
            'x_padded' => self::twoDigits($season) . ' x ' . self::twoDigits($episode),
            'x_plain' => $season . ' x ' . $episode,
            'numeric' => $season . '.' . self::twoDigits($episode),
            default => self::episode($season, $episode),
        };
    }

    /**
     * Every episode a file holds, in a style {@see styled()} writes, so "S02E18-E19" or "2 x 18-19"
     * for a run, "S02E18, E20" for episodes that do not follow each other, and "S01E24, S02E01" for
     * episodes of two seasons. The season is written once for its episodes, which stand in order.
     * Episodes given without a season, where it stands elsewhere, are "E18-E19".
     *
     * @param list<array{int|null, int}> $episodes Each episode as its season and its number.
     */
    public static function ofFile(array $episodes, string $style = 'standard'): string
    {
        sort($episodes);
        $runs = [];
        foreach ($episodes as [$season, $episode]) {
            $first = $episode;
            $last = $runs[array_key_last($runs) ?? -1] ?? null;
            if ($last !== null && $last[0] === $season && $episode <= $last[2] + 1) {
                array_pop($runs);
                $first = $last[1];
            }
            $runs[] = [$season, $first, $episode];
        }
        $text = '';
        $seasonWritten = null;
        foreach ($runs as [$season, $first, $last]) {
            $text .= ($text === '' ? '' : ', ')
                . ($season === null || $season === $seasonWritten ? self::numberIn($style, $first) : self::styled($season, $first, $style))
                . ($last === $first ? '' : '-' . self::numberIn($style, $last));
            $seasonWritten = $season;
        }

        return $text;
    }

    /**
     * The code of a `.plexmatch` episode line, "S01E02", which Plex's own reader of the file
     * matches, so it stays this exact spelling whatever Tabularr shows.
     */
    public static function plexmatch(int $season, int $episode): string
    {
        return sprintf('S%02dE%02d', $season, $episode);
    }

    /** The seasons of a release name, as "S01" or "S01-S03", as scene names spell a season pack. */
    public static function releaseSeasons(int $first, int $last): string
    {
        return $first === $last ? sprintf('S%02d', $first) : sprintf('S%02d-S%02d', $first, $last);
    }

    /**
     * The season and episode parts of a name a split writes, "S01" and "E005", where the episode
     * keeps `$width` digits, the width the source name gave its episode numbers, so the parts sort
     * and read as the source's did.
     *
     * @return array{season: string, number: string}
     */
    public static function fileNameParts(int $season, int $episode, int $width): array
    {
        return ['season' => sprintf('S%02d', $season), 'number' => 'E' . str_pad((string) $episode, $width, '0', STR_PAD_LEFT)];
    }

    /** An episode's number as a style {@see styled()} writes it after its season. */
    private static function numberIn(string $style, int $episode): string
    {
        return match ($style) {
            'x_padded', 'numeric' => self::twoDigits($episode),
            'x_plain' => (string) $episode,
            default => self::number($episode),
        };
    }

    private static function number(int $episode): string
    {
        return 'E' . self::twoDigits($episode);
    }

    private static function twoDigits(int $value): string
    {
        return str_pad((string) $value, 2, '0', STR_PAD_LEFT);
    }
}
