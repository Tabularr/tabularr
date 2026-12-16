<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * Lists which frames of an MP4's video track ffmpeg takes for keyframes.
 *
 * They are the frames the stss table names. The partial sync table stps and the sample group of
 * random access points add frames some programs leave out of stss, which are the keyframes of an
 * open group of pictures. A track with no stss has a keyframe in every frame.
 */
final class Mp4SyncSamples
{
    /** The most keyframes kept, which at 8 bytes or more each bounds the memory of a wrong list. */
    private const int MAX_KEYFRAMES = 500000;

    /**
     * The numbers of the keyframes, counted from 0 and ascending, or null when the track has no
     * usable list.
     *
     * @param array<string, array{type: string, start: int, size: int}> $tables
     * @return non-empty-list<int>|null
     */
    public static function numbers(Mp4BoxReader $reader, array $tables, int $samples): ?array
    {
        $listed = self::listed($reader, $tables['stss'] ?? null, $samples);
        $partial = self::listed($reader, $tables['stps'] ?? null, $samples);
        $grouped = self::grouped($reader, $tables['sbgp'] ?? null, $samples);
        if ($listed === null || $partial === null || $grouped === null) {
            return null;
        }
        if (!isset($tables['stss'])) {
            return $samples <= self::MAX_KEYFRAMES ? range(0, $samples - 1) : null;
        }
        if ($partial !== [] || $grouped !== []) {
            $listed = array_values(array_unique([...$listed, ...$partial, ...$grouped]));
            sort($listed);
        }

        return $listed === [] ? null : $listed;
    }

    /**
     * The frames a table of frame numbers names, none without the table, and null for one that is
     * damaged or too long.
     *
     * The format counts frames from 1, and ffmpeg counts from 0 when the first entry is 0. It also
     * waits at an entry that does not come after the one before it, so nothing behind one counts.
     *
     * @param array{type: string, start: int, size: int}|null $table
     * @return list<int>|null
     */
    private static function listed(Mp4BoxReader $reader, ?array $table, int $samples): ?array
    {
        if ($table === null) {
            return [];
        }
        $entries = $reader->tableEntries($table, 4, 1);
        if ($entries === null || $entries > self::MAX_KEYFRAMES) {
            return null;
        }
        $numbers = [];
        $base = null;
        $previous = -1;
        foreach ($reader->tableWords($table['start'] + 8, $entries) as $words) {
            foreach ($words as $word) {
                $base ??= $word > 0 ? 1 : 0;
                $number = $word - $base;
                if ($number <= $previous || $number >= $samples) {
                    return $numbers;
                }
                $numbers[] = $number;
                $previous = $number;
            }
        }

        return $reader->failure() === null ? $numbers : null;
    }

    /**
     * The frames in the group of random access points, whose table counts frames in runs and gives
     * each run the number of its group, or 0 for none.
     *
     * @param array{type: string, start: int, size: int}|null $table
     * @return list<int>|null
     */
    private static function grouped(Mp4BoxReader $reader, ?array $table, int $samples): ?array
    {
        if ($table === null) {
            return [];
        }
        $version = $reader->bytes($table['start'], 1);
        $countOffset = $version === "\x01" ? 12 : 8;
        $entries = $version === null ? null : $reader->tableEntries($table, $countOffset, 2);
        if ($entries === null) {
            return null;
        }
        $numbers = [];
        $sample = 0;
        foreach ($reader->tablePairs($table['start'] + $countOffset + 4, $entries) as [$count, $group]) {
            if ($group > 0) {
                $last = min($sample + $count, $samples);
                if (count($numbers) + $last - $sample > self::MAX_KEYFRAMES) {
                    return null;
                }
                for ($number = $sample; $number < $last; $number++) {
                    $numbers[] = $number;
                }
            }
            $sample += $count;
            if ($sample >= $samples) {
                break;
            }
        }

        return $reader->failure() === null ? $numbers : null;
    }
}
