<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Library\Exclusions\SystemFolderNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SystemFolderNamesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function systemFolders(): iterable
    {
        foreach ([
            '#recycle', '#snapshot', '@Recycle', '@eaDir', '$RECYCLE.BIN', '$Recycle.Bin',
            'System Volume Information', 'lost+found', '.Trash-1000', '.snapshot', '.snapshots',
            '.zfs', '.stversions', '.@__thumb', '.AppleDouble', '@Recently-Snapshot', '.recycle',
            '.Trashes', '.Spotlight-V100', '.fseventsd', '.TemporaryItems',
        ] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('systemFolders')]
    public function testEachListedFolderIsASystemFolderInAnyCase(string $name): void
    {
        $this->assertTrue(SystemFolderNames::isSystemFolder($name));
        $this->assertTrue(SystemFolderNames::isSystemFolder(strtoupper($name)));
        // The quick test ahead of the split must let every listed name through.
        $this->assertTrue(SystemFolderNames::isInsideSystemFolder('/media/tv/' . strtoupper($name) . '/ep.mkv'));
        $this->assertTrue(SystemFolderNames::isInsideSystemFolder($name . '/ep.mkv'));
    }

    /** The app's own `.trash` is a different folder, and a title may look like a system name. */
    public function testATitleOrTheAppsOwnTrashIsNotASystemFolder(): void
    {
        $this->assertFalse(SystemFolderNames::isSystemFolder('.trash'));
        $this->assertFalse(SystemFolderNames::isSystemFolder('.trash-old'));
        $this->assertFalse(SystemFolderNames::isSystemFolder('.Trash-'));
        $this->assertFalse(SystemFolderNames::isSystemFolder('Recycle (2006)'));
        $this->assertFalse(SystemFolderNames::isSystemFolder('#recycled'));
        $this->assertFalse(SystemFolderNames::isSystemFolder('Lost'));
    }

    public function testAPathIsInsideASystemFolderWhenAnySegmentIsOne(): void
    {
        $this->assertTrue(SystemFolderNames::isInsideSystemFolder('/volume1/video/#snapshot/TV/Show/ep.mkv'));
        $this->assertTrue(SystemFolderNames::isInsideSystemFolder('T:\\$RECYCLE.BIN\\S-1-5-21\\ep.mkv'));
        $this->assertTrue(SystemFolderNames::isInsideSystemFolder('/media/tv/Show/@eaDir'));
        $this->assertFalse(SystemFolderNames::isInsideSystemFolder('/media/tv/Show/Season 01/ep.mkv'));
    }
}
