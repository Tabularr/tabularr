<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\SeenFileIds;
use PHPUnit\Framework\TestCase;

final class SeenFileIdsTest extends TestCase
{
    public function testEachIdIsNewOnceAndWhatIsNoIdIsDropped(): void
    {
        $seen = new SeenFileIds();

        self::assertSame([7, 1, 8, 9], $seen->addNew([7, 1, 7, 0, -3, 8, 9]));
        self::assertSame([2, 70000], $seen->addNew([1, 2, 7, 70000, 9]));
        self::assertSame([], $seen->addNew([70000, 2, 8]));
    }

    /** It keeps half a million files in under a megabyte, where an array keyed by id takes tens of megabytes. */
    public function testALibraryOfFilesIsKeptInLittleMemory(): void
    {
        $seen = new SeenFileIds();
        $before = memory_get_usage();
        $new = 0;
        foreach (array_chunk(range(1, 500_000), 400) as $page) {
            $new += count($seen->addNew($page));
        }

        self::assertSame(500_000, $new);
        self::assertLessThan(1_048_576, memory_get_usage() - $before);
    }
}
