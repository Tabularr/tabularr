<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\Config\SettingsRegistry;
use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchOwner;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Plexmatch\PlexmatchText;
use Tests\Support\PlexmatchDatabaseTest;

/** Whose the file on disk is, and the changes to it. */
final class PlexmatchDiskTest extends PlexmatchDatabaseTest
{
    public function testTheFileIsTheAppsOnlyByTheBytesItWrote(): void
    {
        $this->written([new PlexmatchLine('a.mkv', 1, 1)]);
        $record = $this->record();

        self::assertSame(PlexmatchOwner::App, $this->owner($record));
        self::assertSame(PlexmatchOwner::SomeoneElse, $this->owner(null));
        file_put_contents($this->folder . '/.plexmatch', ' ', FILE_APPEND);
        self::assertSame(PlexmatchOwner::SomeoneElse, $this->owner($record));
        unlink($this->folder . '/.plexmatch');
        self::assertSame(PlexmatchOwner::Nobody, $this->owner($record));
        mkdir($this->folder . '/.plexmatch');
        self::assertSame(PlexmatchOwner::SomeoneElse, $this->owner($record));
        rmdir($this->folder . '/.plexmatch');
    }

    public function testAFileTooLargeToBeTheAppsIsNotRead(): void
    {
        $handle = fopen($this->folder . '/.plexmatch', 'wb');
        self::assertNotFalse($handle);
        self::assertTrue(ftruncate($handle, SettingsRegistry::PLEXMATCH_MAX_BYTES + 1));
        fclose($handle);

        self::assertSame(PlexmatchOwner::SomeoneElse, $this->owner(new PlexmatchRecord('/tv/Show', 1, PlexmatchState::Written, PlexmatchText::hash(''), [], 'tmdbAiring')));
    }

    public function testALinkIsSomeoneElses(): void
    {
        $this->written([]);
        $record = $this->record();
        rename($this->folder . '/.plexmatch', $this->folder . '/kept');
        if (!@symlink($this->folder . '/kept', $this->folder . '/.plexmatch')) {
            self::markTestSkipped('This host makes no symbolic link.');
        }

        self::assertSame(PlexmatchOwner::SomeoneElse, $this->owner($record));
    }

    public function testItWritesEmptiesAndDeletes(): void
    {
        self::assertSucceeded($this->disk()->write($this->folder, 'one'));
        self::assertSame('one', $this->file());
        self::assertTrue($this->disk()->deleteEmptied($this->folder)->isFailure(), 'A file that holds something is never deleted.');
        self::assertSucceeded($this->disk()->write($this->folder, ''));
        self::assertSame('', $this->file());
        self::assertSucceeded($this->disk()->deleteEmptied($this->folder));
        self::assertNull($this->file());
        self::assertSucceeded($this->disk()->deleteEmptied($this->folder));
        self::assertDirectoryDoesNotExist($this->folder . '/.tmp');
    }

    private function owner(?PlexmatchRecord $record): PlexmatchOwner
    {
        return self::assertSucceeded($this->disk()->owner($this->folder, $record));
    }
}
