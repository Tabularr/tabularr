<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\MediaServer\Sync\MediaServerBatchProgress;
use PHPUnit\Framework\TestCase;

/** A read by id in batches counts up once over the whole read, as a read in one batch did. */
final class MediaServerBatchProgressTest extends TestCase
{
    public function testEachBatchIsCountedOntoTheWholeRead(): void
    {
        $heard = [];
        $progress = new MediaServerBatchProgress(
            static function (int $done, int $total, string $detail = '') use (&$heard): void {
                $heard[] = $done . '/' . $total . ' ' . $detail;
            },
            static function (string $detail) use (&$heard): void {
                $heard[] = 'note ' . $detail;
            },
            90,
        );

        $progress->nextBatch();
        $progress->advance(0, 40, 'titles');
        $progress->advance(39, 40, 'titles');
        $progress->note('merging metadata');
        $progress->nextBatch();
        $progress->advance(0, 40, 'titles');
        $progress->advance(20, 40, 'titles');
        $progress->nextBatch();
        $progress->advance(5, 10, 'titles');
        $progress->advance(1, 2, 'Library 1');

        self::assertSame([
            '0/90 titles',
            '39/90 titles',
            'note merging metadata',
            '40/90 titles',
            '60/90 titles',
            '85/90 titles',
            '1/2 Library 1',
        ], $heard);
    }

    /** A batch that reports more items than the read was told of never counts past its total. */
    public function testTheTotalGrowsWhenTheBatchesHoldMoreThanTheReadWasTold(): void
    {
        $heard = [];
        $progress = new MediaServerBatchProgress(
            static function (int $done, int $total) use (&$heard): void {
                $heard[] = $done . '/' . $total;
            },
            static function (): void {},
            10,
        );

        $progress->advance(0, 8, 'titles');
        $progress->nextBatch();
        $progress->advance(4, 8, 'titles');

        self::assertSame(['0/10', '12/16'], $heard);
    }
}
