<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Tasks\Batch\Processors\MovesAheadChunks;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Tasks/Batch/Processors/MovesAheadChunks.php
 *
 * The moves of the next batches are written down together before the first of them is given, a given
 * number of files at a time, and a batch is never split, so one larger than that is written down whole
 * with the batches before it.
 */
final class MovesAheadChunksTest extends TestCase
{
    public function testTheNextBatchesAreWrittenDownBeforeTheFirstOfThemIsGiven(): void
    {
        $events = [];
        $write = static function (array $paths) use (&$events): void {
            $events[] = 'written ' . count($paths) . ' from ' . basename(is_string($paths[0] ?? null) ? $paths[0] : '');
        };

        foreach (MovesAheadChunks::of(self::batches(), 64, $write) as $given) {
            $events[] = 'given ' . basename($given['paths'][0]);
        }

        self::assertSame(['written 64 from 1.mkv', 'given 1.mkv'], array_slice($events, 0, 2));
        self::assertSame(['given 64.mkv', 'written 64 from 65.mkv', 'given 65.mkv'], array_slice($events, 64, 3));
        self::assertSame(['given 128.mkv', 'written 92 from 129.mkv', 'given 129.mkv'], array_slice($events, 129, 3));
        self::assertSame('given w1.mkv', end($events));
        self::assertCount(151 + 3, $events);
    }

    /** The batches are read only as far as the next write goes. */
    public function testTheBatchesAreReadOnlyAsFarAsTheNextWrite(): void
    {
        $read = 0;
        $batches = (static function () use (&$read): \Generator {
            foreach (self::batches() as $batch) {
                $read++;
                yield $batch;
            }
        })();

        foreach (MovesAheadChunks::of($batches, 64, static function (): void {}) as $given) {
            break;
        }

        self::assertSame(64, $read);
    }

    /**
     * 150 batches of one file each and then one batch of 70 files.
     *
     * @return list<array{paths: array<int, string>, mode: string, label: string, meta: array<string, string|null>}>
     */
    private static function batches(): array
    {
        $batches = [];
        foreach (range(1, 150) as $number) {
            $batches[] = ['paths' => ["/library/Title/$number.mkv"], 'mode' => 'single', 'label' => '', 'meta' => []];
        }
        $batches[] = ['paths' => array_map(static fn(int $number): string => "/library/Title/w$number.mkv", range(1, 70)), 'mode' => 'single', 'label' => '', 'meta' => []];

        return $batches;
    }
}
