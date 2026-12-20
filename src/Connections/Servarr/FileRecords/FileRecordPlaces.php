<?php

declare(strict_types=1);

namespace App\Connections\Servarr\FileRecords;

/**
 * Decides which episodes, movie, or tracks each renamed file of a title is to be on, so that no two files
 * are ever sent to one.
 */
final class FileRecordPlaces
{
    /**
     * Each file gets the place it is to have when no other file is on it, then the one it had before the
     * rename, then the one the media manager has it on now, and [] when each is another file's, which leaves
     * the media manager's own answer as it is.
     *
     * @param list<array{wanted: list<int>, own: list<int>, now: list<int>}> $files
     * @param array<int, true> $others What other files of the title are on, which keep their place.
     * @return list<list<int>> By the places the files have in `$files`.
     */
    public static function of(array $files, array $others): array
    {
        $taken = $others;
        $places = array_map(static fn(): array => [], $files);
        // A file that is where it is to be keeps that place whoever else wants it, and every file gets the
        // place it wants before another falls back on it.
        uasort($files, static fn(array $a, array $b): int => ($b['wanted'] === $b['now']) <=> ($a['wanted'] === $a['now']));
        foreach (['wanted', 'own', 'now'] as $choice) {
            foreach ($files as $index => $file) {
                $on = $file[$choice];
                if ($places[$index] === [] && $on !== [] && !array_any($on, static fn(int $id): bool => isset($taken[$id]))) {
                    $places[$index] = $on;
                    $taken += array_fill_keys($on, true);
                }
            }
        }

        return array_values($places);
    }
}
