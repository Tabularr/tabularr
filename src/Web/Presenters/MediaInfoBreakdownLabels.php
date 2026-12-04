<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\MediaInfo\Display\MediaInfoDisplayLabels;

/**
 * Applies the friendly mediainfo format labels to a library-statistics codec breakdown,
 * merging the buckets that collapse onto one name.
 *
 * It runs at presentation rather than in the calculator. A background task computes
 * library statistics and caches them for hours, under `ui.library_stats_ttl_minutes`.
 * Translating before the cache would leave a user who flips the preference seeing the old
 * vocabulary until the next recalculation, and would put a display preference into a cache
 * key. The stored breakdown stays raw and this runs on the way out, so toggling takes
 * effect on the next render.
 *
 * Merging happens because two raw formats can share one label. Matroska's "UTF-8" and an
 * external file's "SubRip" both display as SRT, so their rows become one row whose count
 * is the sum, and the list is re-sorted. The row's filter value becomes the label, and the
 * filter layer expands it back to every raw value it covers, in
 * {@see \App\Web\Query\FilterConditionBuilder}, so a click-through selects the tracks the
 * row counted.
 *
 * The one gap:
 *
 * A breakdown groups by `format` alone, so the audio layer rule has no `format_profile` to
 * read here and "MPEG Audio" stays "MPEG Audio" in the stats panel while the same tracks
 * read "MP3" in the media table. Splitting the bucket would require guessing which of the
 * counted tracks were Layer 3; leaving the raw name is the truthful option.
 */
final class MediaInfoBreakdownLabels
{
    /** Dimension suffix whose rows are a mediainfo `format` breakdown ("audio.codecs"). */
    private const string CODEC_DIMENSION_SUFFIX = '.codecs';

    /**
     * Rewrites the `codecs` list of every track kind in a cached `track_stats` payload.
     *
     * `unique_codecs` is reduced by however many rows the merge removed. Exact in practice:
     * the breakdown stores the top {@see \App\Library\Statistics\LibraryStatisticsCalculator::STORE_N}
     * (100) values and no library has anywhere near that many distinct formats, so every
     * value that could merge is present in the stored rows.
     *
     * Typed as a bare decoded-JSON payload because that is what it is: the cached stats blob
     * comes back from the store untyped, and only the keys touched below are relied on.
     *
     * @param array<array-key, mixed> $trackStats
     * @return array<array-key, mixed>
     */
    public static function applyToTrackStats(array $trackStats, bool $enabled): array
    {
        if (!$enabled) {
            return $trackStats;
        }

        foreach (MediaInfoDisplayLabels::KINDS as $kind) {
            $kindStats = $trackStats[$kind] ?? null;
            if (!is_array($kindStats) || !is_array($kindStats['codecs'] ?? null)) {
                continue;
            }

            /** @var list<array<string, mixed>> $rows */
            $rows = array_values($kindStats['codecs']);
            $merged = self::mergeRows($kind, $rows, 'format');
            $removed = count($rows) - count($merged);

            $kindStats['codecs'] = $merged;
            if ($removed > 0 && isset($kindStats['unique_codecs'])) {
                $kindStats['unique_codecs'] = max(0, Cast::toInt($kindStats['unique_codecs']) - $removed);
            }

            $trackStats[$kind] = $kindStats;
        }

        return $trackStats;
    }

    /**
     * Rewrites the rows of a live "Show All" breakdown, which carry `label` plus the
     * separate `value` the filter link uses.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function applyToBreakdownRows(string $dimension, array $rows, bool $enabled): array
    {
        if (!$enabled) {
            return $rows;
        }

        $kind = self::codecDimensionKind($dimension);
        if ($kind === null) {
            return $rows;
        }

        return self::mergeRows($kind, $rows, 'label');
    }

    /**
     * The stream kind a `<kind>.codecs` dimension breaks down, or null for every other
     * dimension (including `audio.format_commercials`, which is already a friendly name and
     * a different column entirely).
     */
    private static function codecDimensionKind(string $dimension): ?string
    {
        if (!str_ends_with($dimension, self::CODEC_DIMENSION_SUFFIX)) {
            return null;
        }

        $kind = substr($dimension, 0, -strlen(self::CODEC_DIMENSION_SUFFIX));

        return MediaInfoDisplayLabels::translates($kind, 'format') ? $kind : null;
    }

    /**
     * Groups rows by their translated label, summing counts and re-sorting by count.
     *
     * The surviving row keeps the first bucket's other fields and takes the label as its
     * own `value` where one is present, so the filter link points at the merged set rather
     * than at whichever raw value happened to come first.
     *
     * @param list<array<string, mixed>> $rows
     * @param string $labelKey Row key holding the displayed value (`format` in the cached
     *                         panel payload, `label` in a live breakdown).
     * @return list<array<string, mixed>>
     */
    private static function mergeRows(string $kind, array $rows, string $labelKey): array
    {
        /** @var array<string, array<string, mixed>> $byLabel */
        $byLabel = [];

        foreach ($rows as $row) {
            $raw = Cast::toString($row[$labelKey] ?? '');
            // A breakdown carries no format_profile, so the conditional rules stay
            // unresolved here.
            $label = MediaInfoDisplayLabels::label($kind, $raw) ?? $raw;
            $count = Cast::toInt($row['count'] ?? 0);

            if (!isset($byLabel[$label])) {
                $row[$labelKey] = $label;
                if (array_key_exists('value', $row)) {
                    $row['value'] = $label;
                }
                $row['count'] = $count;
                $byLabel[$label] = $row;
                continue;
            }

            $byLabel[$label]['count'] = Cast::toInt($byLabel[$label]['count'] ?? 0) + $count;
        }

        $merged = array_values($byLabel);
        usort(
            $merged,
            static fn(array $a, array $b): int => Cast::toInt($b['count'] ?? 0) <=> Cast::toInt($a['count'] ?? 0),
        );

        return $merged;
    }
}
