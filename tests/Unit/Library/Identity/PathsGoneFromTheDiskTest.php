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
 * that is away, because those rows stay live and their lines are not free. It also says what the walk
 * has read: a folder is read whole once no piece the walk reads later lies in it or holds it and the
 * scan covers it, and a path is read once the scan covers it and no later piece holds it. Outside a
 * scan it holds nothing.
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

    public function testAFolderSplitAcrossPiecesIsReadWholeOnlyAfterItsLastPiece(): void
    {
        $record = new PathsGoneFromTheDisk();
        $record->begin();
        $record->cover(['/media/Series'], []);
        $record->willWalk(['/media/Series/Show/Season 01', '/media/Series/Show/Season 1', '/media/Series/Other']);

        $record->walked(['/media/Series/Show/Season 01']);
        self::assertFalse($record->hasWalkedAllOf('/media/Series/Show'), 'A later piece lies in the folder.');
        self::assertTrue($record->hasWalked('/media/Series/Show/Season 01/A.mkv'));
        self::assertFalse($record->hasWalked('/media/Series/Show/Season 1/A.mkv'), 'A later piece holds the file.');
        self::assertFalse($record->hasWalkedAllOf('/media/Series/Other/Title'), 'A later piece holds the folder.');

        $record->walked(['/media/Series/Show/Season 1']);
        self::assertTrue($record->hasWalkedAllOf('/media/Series/Show'));
        self::assertTrue($record->hasWalked('/media/Series/Show/Season 1/A.mkv'));
        self::assertFalse($record->hasWalkedEverything(), 'The scan covers one folder, not every library.');
    }

    public function testAScanNarrowedToOneFolderNeverReadsTheRestOfItsTitle(): void
    {
        $record = new PathsGoneFromTheDisk();
        $record->begin();
        $record->cover(['/media/Series/Show/Season 1'], ['/media/Series/Film.mkv']);
        $record->willWalk(['/media/Series/Show/Season 1', '/media/Series/Film.mkv']);
        $record->walked(['/media/Series/Show/Season 1', '/media/Series/Film.mkv']);

        self::assertFalse($record->hasWalkedAllOf('/media/Series/Show'), 'The scan does not cover Season 01.');
        self::assertTrue($record->hasWalkedAllOf('/media/Series/Show/Season 1'));
        self::assertTrue($record->hasWalkedAllOf('/media/Series/Film.mkv'), 'A film kept loose is its own title.');
        self::assertFalse($record->hasWalked('/media/Series/Show/Season 01/A.mkv'));
        self::assertTrue($record->hasWalked('/media/Series/Show/Season 1/A.mkv'));
    }

    public function testAScanOfEveryLibraryHasReadEverythingOnceItsPiecesAreRead(): void
    {
        $record = new PathsGoneFromTheDisk();
        self::assertFalse($record->hasWalkedAllOf('/media/Series/Show'), 'Outside a scan nothing is read.');
        $record->begin();
        $record->cover([], []);
        self::assertTrue($record->hasWalkedEverything());
        self::assertTrue($record->hasWalkedAllOf('/media/Series/Show'));

        $record->end();
        self::assertFalse($record->hasWalkedEverything(), 'An ended record knows nothing.');
        self::assertFalse($record->hasWalked('/media/Series/Show/A.mkv'));
    }
}
