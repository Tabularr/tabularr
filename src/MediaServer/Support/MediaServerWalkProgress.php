<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Core\Progress\ProgressCount;

/**
 * Composes the "x of y" line a paged library walk shows while it is inside one library.
 *
 * Libraries are the wrong unit to watch a walk with. Both media-server syncs report their
 * phase progress in libraries through
 * {@see \App\Library\ValueObjects\ScanPhase::unit()}, which is the right unit for the
 * percent arithmetic and a useless one for the dashboard, because a music library is one
 * countable unit that takes hundreds of paged requests to cross. A Jellyfin walk of a large music library
 * sat on one unchanging line for about 35 minutes, which reads as a hung scan while the walk
 * was healthy and had no way to say so.
 *
 * The answer is nesting rather than a change of unit.
 * {@see \App\Core\Progress\WorkProgressListener::note()} exists for a nested API walk and
 * proves liveness without advancing the parent's completed-unit count, so the library
 * counter keeps owning the percent while the page loop owns the description. Switching the
 * phase unit to items would need a cross-library total nobody can know before walking, and
 * would move the bar backwards every time a new library started.
 *
 * It is a formatter rather than a listener wrapper. Holding the listener would make this an
 * injectable with a class-typed dependency, which the DI rule forbids `new`-ing per library.
 * Composing a string keeps it pure, the callers hold their own listener, and this stays
 * testable without a mock.
 *
 * Both services share it for the reason they share {@see MediaServerScopeDispatch}. Plex and
 * the Jellyfin family speak different item vocabularies, `10` against `'Audio'`, and must
 * render the same noun for the same thing, or the dashboard implies a user's Plex tracks and
 * their Jellyfin songs are different work. Both vocabulary maps live here side by side, so
 * drift has to be deliberate.
 */
final class MediaServerWalkProgress
{
    /**
     * Jellyfin and Emby `IncludeItemTypes` values mapped to the noun shown to a user.
     *
     * Keys are the grain names in
     * {@see \App\Connections\Jellyfin\Services\JellyfinFamilySyncService}'s `WALK_GRAINS`. An unlisted
     * type means a walk was added without updating this map, and falls back to the generic
     * noun rather than guessing.
     */
    private const array JELLYFIN_UNITS = [
        'Movie'      => 'movies',
        'Series'     => 'series',
        'Season'     => 'seasons',
        'Episode'    => 'episodes',
        'MusicAlbum' => 'albums',
        'Audio'      => 'tracks',
    ];

    /** Plex `type` query values mapped to the same nouns. */
    private const array PLEX_UNITS = [
        1  => 'movies',
        2  => 'series',
        3  => 'seasons',
        4  => 'episodes',
        8  => 'artists',
        9  => 'albums',
        10 => 'tracks',
    ];

    public const string FALLBACK_UNIT = 'items';

    /**
     * The noun for one Jellyfin or Emby grain, so `['Audio']` gives `'tracks'`.
     *
     * @param list<string> $itemTypes the walk's `IncludeItemTypes`. A single-grain walk has
     *        a noun and a multi-grain one does not.
     */
    public static function jellyfinUnit(array $itemTypes): string
    {
        if (count($itemTypes) !== 1) {
            return self::FALLBACK_UNIT;
        }

        return self::JELLYFIN_UNITS[$itemTypes[0]] ?? self::FALLBACK_UNIT;
    }

    /** The noun for one Plex `type`, so `10` gives `'tracks'`. */
    public static function plexUnit(int $type): string
    {
        return self::PLEX_UNITS[$type] ?? self::FALLBACK_UNIT;
    }

    /**
     * How far through one library or section a paged walk has got, from 0 to 1. It is the
     * companion to {@see page()} and the half that moves the percent rather than the text.
     *
     * The nesting this class describes cuts both ways. Keeping the library counter as the
     * unit stops the bar rewinding when a new library starts, and it also means the percent
     * stands still for as long as one library takes: 31 minutes on Jellyfin and 56 on Emby
     * for a single large music library, with this page line ticking over the whole
     * time. Handing the fraction to
     * {@see \App\Core\Progress\WorkProgressListener::note()} lets the listener spend that
     * library's share of the bar smoothly without completing the unit.
     *
     * Clamped for the reason `page()` clamps: the caller counts by whole pages, so the last
     * one overshoots the total.
     *
     * A `$total` of 0 yields 0.0, because an unknown denominator means no idea rather than
     * finished.
     */
    public static function unitFraction(int $done, int $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }

        return min(1.0, max(0.0, $done / $total));
    }

    /**
     * One page landed: `Music: 30,500 of 59,200 tracks`.
     *
     * `$done` is clamped to `$total`, because the caller counts by whole pages and the last
     * one overshoots. Reporting "296,500 of 296,000" would read as a bug in the line the
     * user turned to in order to trust the walk.
     *
     * A `$total` of 0 drops the denominator rather than dividing by it, giving
     * `Music: 500 tracks`. Both servers return a total on every page, and a walk that has
     * to guess says less rather than something false.
     */
    public static function page(string $libraryName, string $unit, int $done, int $total): string
    {
        return self::prefixed($libraryName, (new ProgressCount('', $done, $total, $unit))->figure());
    }

    /**
     * The same page as a count, for a listener with a count cell, which draws the count there and
     * the library's name, with `$suffix` such as {@see slowServer()}'s clause, as the message.
     */
    public static function count(string $libraryName, string $unit, int $done, int $total, string $suffix = ''): ProgressCount
    {
        return new ProgressCount(ltrim(trim($libraryName) . $suffix, ' ,'), $done, $total, $unit);
    }

    /**
     * Whether an advance's detail is one of the nouns a walk counts, as the read of titles by ID
     * names its units `titles`, so its numbers are a count of those and not of libraries.
     */
    public static function isUnit(string $detail): bool
    {
        return in_array($detail, [...array_values(self::JELLYFIN_UNITS), ...array_values(self::PLEX_UNITS), self::FALLBACK_UNIT, 'titles'], true);
    }

    /**
     * How long a page may take before the line says the server is slow. A healthy page of 500
     * takes about a second, and Emby's album pages took 31 s in a large library's first scan.
     */
    public const int SLOW_PAGE_SECONDS = 10;

    /**
     * A clause naming a slow server, `, Emby answers slowly, 31 s per page`, or '' for a page
     * answered in under {@see SLOW_PAGE_SECONDS}. It tells a slow server from a stuck app.
     */
    public static function slowServer(string $serverLabel, float $pageSeconds): string
    {
        if ($pageSeconds < self::SLOW_PAGE_SECONDS) {
            return '';
        }

        return sprintf(', %s answers slowly, %d s per page', $serverLabel, (int) round($pageSeconds));
    }

    /**
     * A named stretch of one library's work with no countable unit, such as the count probe,
     * the stale sweep or the metadata merge. Without these the walk's last page line stays
     * on screen for however long the tail takes, which reads as frozen at 100% of its pages.
     */
    public static function stage(string $libraryName, string $detail): string
    {
        return self::prefixed($libraryName, $detail);
    }

    private static function prefixed(string $libraryName, string $body): string
    {
        $name = trim($libraryName);

        return $name === '' ? $body : $name . ': ' . $body;
    }
}
