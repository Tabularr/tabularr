<?php

declare(strict_types=1);

namespace Tests\Unit\Library\RecentChanges;

use App\Library\RecentChanges\ChangedTitles;
use App\Library\RecentChanges\ConnectionChange;
use PHPUnit\Framework\TestCase;

/** The titles a part's changes name are counted once each, and a file no library holds names none. */
final class ChangedTitlesTest extends TestCase
{
    public function testEachTitleCountsOnceWhateverItsChangesAndFiles(): void
    {
        $titles = new ChangedTitles(3, static fn(string $path): ?string => str_starts_with($path, '/lib/') ? dirname($path) : null);

        $titles->add([
            new ConnectionChange('a', null, ['/lib/Show A/e1.mkv', '/lib/Show A/e2.mkv']),
            new ConnectionChange('b', null, [], ['/lib/Show B/e1.mkv']),
            new ConnectionChange('c', null, ['/elsewhere/Movie/m.mkv']),
        ]);
        self::assertSame(2, $titles->count());
        self::assertFalse($titles->reachedMost());

        $titles->add([new ConnectionChange('d', null, ['/lib/Show A/e3.mkv']), new ConnectionChange('e', null, ['/lib/Show C/e1.mkv'])]);
        self::assertSame(3, $titles->count());
        self::assertTrue($titles->reachedMost());
    }
}
