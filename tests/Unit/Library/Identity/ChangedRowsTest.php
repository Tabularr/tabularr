<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\ChangedRows;
use PHPUnit\Framework\TestCase;

final class ChangedRowsTest extends TestCase
{
    public function testEachLevelKeepsItsOwnIdsOnceAndDropsWhatIsNoId(): void
    {
        $rows = new ChangedRows();
        $rows->title(1);
        $rows->titles([1, 2, 0]);
        $rows->volume(3);
        $rows->volume(-3);
        $rows->entry(4);
        $rows->entry(0);
        $rows->file(5);
        $rows->file(5);

        self::assertSame(['titles' => [1, 2], 'volumes' => [3], 'entries' => [4], 'files' => [5]], $rows->toArray());
    }

    /** A first merge changes every episode of the library, which copying the list for each makes minutes of. */
    public function testAHundredThousandRowsAreKeptInSeconds(): void
    {
        $rows = new ChangedRows();
        $start = hrtime(true);
        for ($id = 1; $id <= 100_000; $id++) {
            $rows->entry($id);
            $rows->title($id);
            $rows->titles([$id]);
        }

        self::assertCount(100_000, $rows->entryIds());
        self::assertLessThan(5.0, (hrtime(true) - $start) / 1e9);
    }

    public function testAbsorbAddsEveryLevelOfTheOther(): void
    {
        $rows = ChangedRows::fromArray(['titles' => [1], 'files' => [5]]);
        $rows->absorb(ChangedRows::fromArray(['titles' => [1, 2], 'volumes' => [3], 'entries' => [4], 'files' => [6]]));

        self::assertSame(['titles' => [1, 2], 'volumes' => [3], 'entries' => [4], 'files' => [5, 6]], $rows->toArray());
    }

    /** A lane's summary crosses a process as JSON, and a line cut short reads as no change. */
    public function testItSurvivesTheLaneSummaryAndReadsAMalformedOneAsEmpty(): void
    {
        $rows = ChangedRows::fromArray(['titles' => [1], 'volumes' => [2], 'entries' => [3], 'files' => [4]]);

        self::assertSame($rows->toArray(), ChangedRows::fromArray(json_decode((string) json_encode($rows->toArray()), true))->toArray());
        $empty = (new ChangedRows())->toArray();
        self::assertSame($empty, ChangedRows::fromArray(null)->toArray());
        self::assertSame($empty, ChangedRows::fromArray(['titles' => 'x', 'files' => [0, -1]])->toArray());
    }
}
