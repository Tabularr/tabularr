<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Library\Paths\TitlePathResolver;

/**
 * The absolute numbers a series file name gives, as `Show - 076 - Title.mkv` and `Show - 076-077.mkv` do.
 *
 * An absolute number counts the episodes of a show from its first without seasons, which is how anime is
 * often named. The number is three digits after a spaced hyphen, because one or two digits are the
 * extended notation's episode of the season folder and a longer run is a year or a code. It never becomes
 * an episode number, since the name says no season, so a file named this way joins only an episode Sonarr
 * gave that absolute number. A player reads such a name as the season of its season folder, or season 1
 * without one, and the absolute number as the episode, which is what {@see shownAs()} answers.
 *
 * A name that numbers its episode another way before those digits holds no absolute number, because the
 * digits then begin the episode's title, as in `Show - 2019-05-01 - 100 Days In.mkv` and
 * `Show - 1x05 - 220 Volts.mkv`.
 *
 * A long series numbers its episodes past 999 in four digits, as in `Show - 1001 - Title.mkv`, which
 * {@see longOf()} reads. Four digits are as often a year or a resolution, as in `Show - 2019 - Title.mkv`
 * and `Show - 1080 - Title.mkv`, so every caller of {@see heldOf()} joins them only to an episode Sonarr
 * gave that absolute number, and a year or a resolution that no episode of the series holds joins nothing.
 */
final class AbsoluteEpisodeName
{
    /**
     * A date, a season and episode joined by `x`, or an episode word with its number, each of which
     * numbers an episode by itself.
     */
    private const string OTHER_NUMBERING = '/\b(?:19|20)\d{2}[-. ]\d{1,2}[-. ]\d{1,2}\b|\b\d{1,2}x\d{2,3}\b|\bE(?:p(?:isode)?)?\.?\s?\d{1,4}\b/i';

    /** The most episodes one range may hold, as {@see EpisodeParser} allows. */
    private const int MAX_RANGE = 100;

    /** The season a player puts a video named in absolute numbers in when no season folder holds it. */
    public const int SEASON = 1;

    /**
     * The absolute numbers of a name that holds no season and episode, or none.
     *
     * @return list<int>
     */
    public static function of(string $fileName): array
    {
        $name = basename($fileName);
        if (preg_match('/S\d{1,4}E\d{1,4}/i', $name) === 1) {
            return [];
        }

        return self::in(pathinfo($name, PATHINFO_FILENAME), true);
    }

    /**
     * The four-digit absolute numbers of a name that gives no three-digit one and holds no season and
     * episode, or none. A range may run from three digits to four, as `Show - 999-1000.mkv` does.
     *
     * Four digits are as often a year or a resolution, so a caller joins them only to an episode Sonarr
     * gave that absolute number, which is why they are apart from {@see of()}.
     *
     * @return list<int>
     */
    public static function longOf(string $fileName): array
    {
        $name = basename($fileName);
        if (preg_match('/S\d{1,4}E\d{1,4}/i', $name) === 1 || self::of($name) !== []) {
            return [];
        }
        $numbers = self::read(pathinfo($name, PATHINFO_FILENAME), '\d{3,4}', true);

        return $numbers !== [] && max($numbers) > 999 ? $numbers : [];
    }

    /**
     * The absolute numbers of a name that a caller may join to the episodes Sonarr numbered: those of
     * {@see of()}, else those of {@see longOf()}.
     *
     * @return list<int>
     */
    public static function heldOf(string $fileName): array
    {
        return self::of($fileName) ?: self::longOf($fileName);
    }

    /**
     * The absolute numbers a text holds after a spaced hyphen, as the part of a name after its `S01E05` does.
     *
     * @param bool $wholeName Whether the text is a whole name, in which another numbering before the
     *        digits makes them the start of the episode's title.
     * @return list<int>
     */
    public static function in(string $text, bool $wholeName = false): array
    {
        return self::read($text, '\d{3}', $wholeName);
    }

    /**
     * The numbers of the first run of digits after a spaced hyphen that the digit pattern matches whole.
     *
     * @return list<int>
     */
    private static function read(string $text, string $digits, bool $wholeName): array
    {
        if (preg_match('/(?:^|\s)-\s(?<start>' . $digits . ')(?:-(?<end>' . $digits . '))?(?=\s|$)/', $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return [];
        }
        if ($wholeName && preg_match(self::OTHER_NUMBERING, substr($text, 0, $match[0][1])) === 1) {
            return [];
        }
        $start = (int) $match['start'][0];
        if (($match['end'][0] ?? '') === '') {
            return [$start];
        }
        $end = (int) $match['end'][0];

        return $end < $start || $end - $start >= self::MAX_RANGE ? [] : range($start, $end);
    }

    /**
     * The season and episode numbers a player reads from the name of a video that holds these episodes,
     * where the name is in absolute numbers and they are the episodes' own. Any other video is shown at
     * its episodes' own numbers, which are returned as they are.
     *
     * Plex reads an NFO file only where its numbers are the ones of the video's name, so the file of a
     * video named `Show - 076 - Title.mkv` says season 1 episode 76, though Sonarr numbers that episode
     * S00E01 in aired order, and the file of `Season 02/Show - 104 - Title.mkv` says season 2 episode 104,
     * which is what Plex 1.43.3 read on 2026-11-28.
     *
     * @param list<array{id: int, season: int, episode: int, absolute: int|null}> $entries The video's episodes, in its order.
     * @return list<array{id: int, season: int, episode: int, absolute: int|null}>
     */
    public static function shownAs(string $fileName, array $entries): array
    {
        $numbers = self::heldOf($fileName);
        if ($numbers === [] || $numbers !== array_map(static fn(array $entry): ?int => $entry['absolute'], $entries)) {
            return $entries;
        }

        $season = TitlePathResolver::seasonFolderNumber($fileName) ?? self::SEASON;

        return array_map(static fn(array $entry): array => ['id' => $entry['id'], 'season' => $season, 'episode' => $entry['absolute'] ?? $entry['episode'], 'absolute' => $entry['absolute']], $entries);
    }
}
