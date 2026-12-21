<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Http\Request;
use App\Web\Presenters\ListRowsRead;
use PHPUnit\Framework\TestCase;

/** Pins which rows a read of a live list draws in full. */
final class ListRowsReadTest extends TestCase
{
    public function testAReadThatNamesItsRowsDrawsTheNamedRowsAndTheRowsThePageLacks(): void
    {
        $read = ListRowsRead::fromRequest(new Request('GET', '/', ['shown' => '4, 3,1', 'changed' => '5,1']));

        self::assertTrue($read->partial);
        self::assertSame([true, false, false, true, true], array_map($read->drawsInFull(...), [5, 4, 3, 2, 1]));
    }

    public function testAReadWithoutTheRowsThePageShowsOrWithTooManyDrawsEveryRow(): void
    {
        $tooMany = implode(',', range(1, ListRowsRead::MAX_IDS + 1));
        foreach ([['changed' => '5'], ['shown' => $tooMany, 'changed' => '5'], ['shown' => '4', 'changed' => $tooMany]] as $query) {
            $read = ListRowsRead::fromRequest(new Request('GET', '/', $query));
            self::assertFalse($read->partial);
            self::assertTrue($read->drawsInFull(4));
        }
        self::assertTrue(ListRowsRead::whole()->drawsInFull(4));
    }
}
