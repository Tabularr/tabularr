<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

/**
 * Draws a stratified sample of titles: each stratum of kind, library path, decade and original
 * language gives its share of the sample, rounded by the largest remainder.
 *
 * Within a stratum the titles are taken in an order the seed fixes, so the same seed draws the
 * same sample and a rerun is comparable.
 */
final class CalibrationSampler
{
    /**
     * The ids of a sample of the given size, ascending.
     *
     * @param list<array{id: int, stratum: string}> $titles
     * @return list<int>
     */
    public static function sample(array $titles, int $size, string $seed): array
    {
        if ($size <= 0) {
            return [];
        }
        if ($size >= count($titles)) {
            $all = array_map(static fn(array $title): int => $title['id'], $titles);
            sort($all);

            return $all;
        }

        $strata = [];
        foreach ($titles as $title) {
            $strata[$title['stratum']][] = $title['id'];
        }
        ksort($strata);

        $total = count($titles);
        $shares = [];
        $remainders = [];
        foreach ($strata as $stratum => $ids) {
            $exact = count($ids) * $size / $total;
            $shares[$stratum] = (int) floor($exact);
            $remainders[$stratum] = $exact - floor($exact);
        }
        $left = $size - array_sum($shares);
        uksort($remainders, static fn(string $a, string $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        foreach (array_keys($remainders) as $stratum) {
            if ($left <= 0) {
                break;
            }
            $shares[$stratum]++;
            $left--;
        }

        $picked = [];
        foreach ($strata as $stratum => $ids) {
            usort($ids, static fn(int $a, int $b): int => [crc32($seed . ':' . $a), $a] <=> [crc32($seed . ':' . $b), $b]);
            array_push($picked, ...array_slice($ids, 0, $shares[$stratum]));
        }
        sort($picked);

        return $picked;
    }

    /** The stratum a title falls in. */
    public static function stratum(string $kind, string $libraryPath, ?int $decade, string $language): string
    {
        return $kind . '|' . $libraryPath . '|' . ($decade ?? '') . '|' . $language;
    }
}
