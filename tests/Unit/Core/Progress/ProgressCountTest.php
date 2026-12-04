<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Progress;

use App\Core\Progress\ProgressCount;
use PHPUnit\Framework\TestCase;

/** The count a walk inside one unit sends for the count cell, and how it crosses from a lane's process. */
final class ProgressCountTest extends TestCase
{
    /** The units read are held to the total, because a walk counts by whole pages and its last page passes the total. */
    public function testTheFigureHoldsTheUnitsReadToTheTotal(): void
    {
        self::assertSame('149,000 of 296,000 tracks', (new ProgressCount('Music', 149000, 296000, 'tracks'))->figure());
        self::assertSame('296,000 of 296,000 tracks', (new ProgressCount('Music', 296500, 296000, 'tracks'))->figure());
        self::assertSame('500 tracks', (new ProgressCount('Music', 500, 0, 'tracks'))->figure());
        self::assertSame('0 of 3 titles', (new ProgressCount('', -1, 3, 'titles'))->figure());
    }

    public function testACountCrossesFromALanesProcessWhole(): void
    {
        $count = new ProgressCount('Music on Plex', 10, 40, 'albums');

        self::assertEquals($count, ProgressCount::fromArray($count->toArray()));
    }

    /** A count that is not whole is dropped, so the row shows no count rather than a wrong one. */
    public function testACountThatIsNotWholeIsDropped(): void
    {
        self::assertNull(ProgressCount::fromArray(null));
        self::assertNull(ProgressCount::fromArray(['done' => 1, 'total' => 2]));
        self::assertNull(ProgressCount::fromArray(['done' => '1', 'total' => 2, 'unit' => 'tracks']));
        self::assertNull(ProgressCount::fromArray(['done' => 1, 'total' => 2, 'unit' => '']));
        self::assertEquals(new ProgressCount('', 1, 2, 'tracks'), ProgressCount::fromArray(['done' => 1, 'total' => 2, 'unit' => 'tracks']));
    }
}
