<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\PathsGoneFromTheDisk;
use PHPUnit\Framework\TestCase;

/**
 * Covers what a scan's record says the walk has read: a folder is read whole once no piece the walk
 * reads later lies in it or holds it and the scan covers it, and a path is read once the scan covers it
 * and no later piece holds it.
 */
final class PathsGoneFromTheDiskTest extends TestCase
{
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
