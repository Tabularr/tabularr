<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

/**
 * Gives a run's batches back one by one, and calls `$write` with the paths of the next batches before
 * the first of them is given, up to `$size` files at a time, so a task that knows where its files go
 * writes their moves down together, with one sync, before the first of them moves. A batch is never
 * split, so one larger than `$size` is written down whole with the batches before it, and the batches
 * are read only as far as the next write goes.
 */
final class MovesAheadChunks
{
    /**
     * @template TBatch of array{paths: array<int, string>, mode: string, label: string, meta: array<string, string|null>}
     * @param iterable<int, TBatch> $batches
     * @param \Closure(list<string>): void $write
     * @return \Generator<int, TBatch>
     */
    public static function of(iterable $batches, int $size, \Closure $write): \Generator
    {
        $chunk = [];
        $paths = [];
        foreach ($batches as $batch) {
            $chunk[] = $batch;
            foreach ($batch['paths'] as $path) {
                $paths[] = $path;
            }
            if (count($paths) >= $size) {
                $write($paths);
                yield from $chunk;
                $chunk = [];
                $paths = [];
            }
        }
        if ($chunk !== []) {
            $write($paths);
            yield from $chunk;
        }
    }
}
