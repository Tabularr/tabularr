<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

/**
 * The track a filter or style rule names on a video, audio or text source. A rule carries
 * it under the `track` key as a 1-based position, "last", "same" or "none", and a rule
 * without the key applies to any track. Every reader and writer of the key goes through
 * this class.
 *
 * "same" ties a filter rule to the other Same rules on its source in its AND run, so all of
 * them must hold on one track. "none" ties it to the other No track rules on its source in
 * its AND run the same way, but the run then needs a file with no track on which all of them
 * hold, which is how a filter says "no English subtitle track that is not forced". A style
 * tests one cell and has nothing to tie to, so the style readers {@see ofStyle()} and
 * {@see carryStyle()} read both as any track.
 */
final class TrackPosition
{
    public const string KEY = 'track';
    public const string LAST = 'last';
    public const string SAME = 'same';
    public const string NONE = 'none';

    /** The highest position accepted. The reference library tops out at 55 subtitle tracks. */
    public const int MAX = 99;

    /**
     * The position a raw `track` value names on `$source`, or null for any track. A value
     * on a source without tracks, or outside 1 to MAX, reads as any track.
     */
    public static function parse(mixed $raw, string $source): int|string|null
    {
        if (!MediaTableMetadata::isMultiTrackSource($source)) {
            return null;
        }
        if (is_string($raw)) {
            $raw = strtolower(trim($raw));
            if ($raw === self::LAST || $raw === self::SAME || $raw === self::NONE) {
                return $raw;
            }
            if (preg_match('/^[1-9][0-9]*$/', $raw) !== 1) {
                return null;
            }
            $raw = (int) $raw;
        }
        if (!is_int($raw) || $raw < 1 || $raw > self::MAX) {
            return null;
        }

        return $raw;
    }

    /**
     * The position a rule names, or null for any track.
     *
     * @param array<array-key, mixed> $rule
     */
    public static function ofRule(array $rule): int|string|null
    {
        return self::parse($rule[self::KEY] ?? null, is_string($rule['source'] ?? null) ? $rule['source'] : '');
    }

    /**
     * The position a style names, or null for any track. A style needs one track column to
     * name a position, and it reads "same" and "none" as any track.
     *
     * @param array<array-key, mixed> $style
     */
    public static function ofStyle(array $style): int|string|null
    {
        return self::ofColumns($style[self::KEY] ?? null, $style['columns'] ?? null);
    }

    private static function ofColumns(mixed $raw, mixed $columns): int|string|null
    {
        foreach (is_array($columns) ? $columns : [] as $column) {
            $source = is_array($column) ? ($column['source'] ?? null) : null;
            $position = self::parse($raw, is_string($source) ? $source : '');
            if ($position !== null) {
                return $position === self::SAME || $position === self::NONE ? null : $position;
            }
        }

        return null;
    }

    /**
     * Copies the position `$raw` names onto `$normalized`, the rebuilt rule a sanitizer
     * returns. A rule for any track gets no key, so stored presets stay as they were.
     *
     * @param array<string, mixed> $normalized
     * @return array<string, mixed>
     */
    public static function carry(array $normalized, mixed $raw): array
    {
        unset($normalized[self::KEY]);
        $position = self::parse($raw, is_string($normalized['source'] ?? null) ? $normalized['source'] : '');
        if ($position !== null) {
            $normalized[self::KEY] = $position;
        }

        return $normalized;
    }

    /**
     * {@see carry()} for a style, which drops "same" and "none" so the style stores any track.
     *
     * @param array<string, mixed> $normalized
     * @return array<string, mixed>
     */
    public static function carryStyle(array $normalized, mixed $raw): array
    {
        unset($normalized[self::KEY]);
        $position = self::ofColumns($raw, $normalized['columns'] ?? null);
        if ($position !== null) {
            $normalized[self::KEY] = $position;
        }

        return $normalized;
    }

    /**
     * True when `$position` names the track at 0-based `$index` of `$count` tracks.
     * Any track matches every index, and so do "same" and "none", which a style reads as any
     * track.
     */
    public static function matchesIndex(int|string|null $position, int $index, int $count): bool
    {
        if ($position === null || $position === self::SAME || $position === self::NONE) {
            return true;
        }
        if (is_int($position)) {
            return $index === $position - 1;
        }

        return $index === $count - 1;
    }
}
