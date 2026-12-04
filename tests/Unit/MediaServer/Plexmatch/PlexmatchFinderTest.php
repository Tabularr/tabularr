<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchOwner;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Plexmatch\PlexmatchText;
use Tests\Support\PlexmatchDatabaseTest;

/** A file that came along with a folder something else moved is still the app's. */
final class PlexmatchFinderTest extends PlexmatchDatabaseTest
{
    private string $moved;

    protected function setUp(): void
    {
        parent::setUp();
        $this->moved = dirname($this->folder) . '/Moved Show';
        $this->written([new PlexmatchLine('Season 02/S02E01.mkv', 1, 3)]);
    }

    public function testTheFileInItsFolder(): void
    {
        self::assertSame([$this->folder, PlexmatchOwner::App], $this->found($this->folder));
        self::assertSame([null, PlexmatchOwner::Nobody], $this->found($this->moved));
    }

    public function testAFolderMovedWholeTookItsFileAlong(): void
    {
        rename($this->folder, $this->moved);

        self::assertSame([$this->folder, PlexmatchOwner::App], $this->found($this->moved));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM plexmatch_files'), 'Looking changes nothing.');

        $record = self::assertSucceeded($this->finder()->at($this->moved))['record'];
        self::assertInstanceOf(PlexmatchRecord::class, $record);
        self::assertSame($this->moved, $this->finder()->follow($record, $this->moved)->folder);
        self::assertSame([$this->moved, PlexmatchOwner::App], $this->found($this->moved));
        self::assertNull(self::assertSucceeded($this->records()->find($this->folder)));
    }

    public function testACopyBesideTheOriginalIsSomeoneElses(): void
    {
        mkdir($this->moved);
        copy($this->folder . '/.plexmatch', $this->moved . '/.plexmatch');

        self::assertSame([null, PlexmatchOwner::SomeoneElse], $this->found($this->moved));
    }

    public function testAFileTheAppNeverWroteIsSomeoneElses(): void
    {
        mkdir($this->moved);
        file_put_contents($this->moved . '/.plexmatch', "ep: S01E01: a.mkv\n");
        unlink($this->folder . '/.plexmatch');

        self::assertSame([null, PlexmatchOwner::SomeoneElse], $this->found($this->moved));
        mkdir($this->moved . '/Season 01/.plexmatch', 0o777, true);
        self::assertSame([null, PlexmatchOwner::SomeoneElse], $this->found($this->moved . '/Season 01'));
    }

    /** A copy in another library reads the same while the first one's disk is away. */
    public function testACopyIsSomeoneElsesWhileTheOriginalsDiskIsAway(): void
    {
        mkdir($this->moved);
        copy($this->folder . '/.plexmatch', $this->moved . '/.plexmatch');
        $this->exec("UPDATE plexmatch_files SET folder_path = '" . dirname($this->folder) . "/away/Some Show'");
        self::assertSame([null, PlexmatchOwner::SomeoneElse], $this->found($this->moved), 'The folder above is gone.');

        mkdir(dirname($this->folder) . '/away');
        self::assertSame([null, PlexmatchOwner::SomeoneElse], $this->found($this->moved), 'The folder above is an empty mount point.');

        mkdir(dirname($this->folder) . '/away/Another Show');
        self::assertSame([dirname($this->folder) . '/away/Some Show', PlexmatchOwner::App], $this->found($this->moved));
    }

    /** Every emptied file reads alike, so the bytes say nothing. */
    public function testAnEmptyFileOfSomeoneElseIsTheirs(): void
    {
        $emptied = new PlexmatchRecord($this->folder, 1, PlexmatchState::Emptied, PlexmatchText::hash(''), [], 'tmdbAiring');
        self::assertSucceeded($this->records()->save($emptied));
        unlink($this->folder . '/.plexmatch');
        mkdir($this->moved);
        file_put_contents($this->moved . '/.plexmatch', '');
        self::assertSame([null, PlexmatchOwner::SomeoneElse], $this->found($this->moved));

        $this->exec("UPDATE media_titles SET title_path = '" . $this->moved . "' WHERE id = 1");
        self::assertSame([$this->folder, PlexmatchOwner::App], $this->found($this->moved), 'It is the series the file was emptied for.');
    }

    /** @return array{string|null, PlexmatchOwner} */
    private function found(string $folder): array
    {
        $found = self::assertSucceeded($this->finder()->at($folder));

        return [$found['record']?->folder, $found['owner']];
    }
}
