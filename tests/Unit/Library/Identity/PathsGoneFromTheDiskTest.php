<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\PathsGoneFromTheDisk;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Library/Identity/PathsGoneFromTheDisk.php
 *
 * The record of a running scan holds the paths its walk did not list, but for those beneath a folder
 * whose rows the scan keeps without asking the disk, such as a folder it could not open or a share
 * that is away, because those rows stay live and their lines are not free. Outside a scan it holds
 * nothing.
 */
final class PathsGoneFromTheDiskTest extends TestCase
{
    public function testAPathBeneathAFolderTheScanKeepsIsNotRecorded(): void
    {
        $gone = new PathsGoneFromTheDisk();
        $gone->begin();

        $gone->add(
            ['/tv/Show/Season 01/a.mkv', '/tv/Locked/Season 01/b.mkv', '/tv/Locked', '/tv/Lockedown/c.mkv', '/mnt/away/d.mkv'],
            ['/tv/Locked', '/mnt/away'],
        );

        self::assertTrue($gone->holds('/tv/Show/Season 01/a.mkv'));
        self::assertFalse($gone->holds('/tv/Locked/Season 01/b.mkv'), 'A file beneath a folder the walk could not open stays live.');
        self::assertFalse($gone->holds('/tv/Locked'), 'The folder itself is kept.');
        self::assertTrue($gone->holds('/tv/Lockedown/c.mkv'), 'A folder whose name only starts the same is not beneath it.');
        self::assertFalse($gone->holds('/mnt/away/d.mkv'), 'A file on a share that is away stays live.');
        self::assertSame(['/tv/Show/Season 01/a.mkv', '/tv/Lockedown/c.mkv'], $gone->pathsFrom(0));
    }

    public function testNothingIsRecordedOutsideAScan(): void
    {
        $gone = new PathsGoneFromTheDisk();
        $gone->add(['/tv/Show/a.mkv']);

        self::assertFalse($gone->isKept());
        self::assertFalse($gone->holds('/tv/Show/a.mkv'));

        $gone->begin();
        $gone->add(['/tv/Show/a.mkv']);
        $gone->end();

        self::assertFalse($gone->holds('/tv/Show/a.mkv'), 'The record ends with its scan.');
    }
}
