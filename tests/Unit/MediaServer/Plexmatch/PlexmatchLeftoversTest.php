<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\MediaServer\Plexmatch\PlexmatchLeftovers;
use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use Tests\Support\PlexmatchDatabaseTest;

/** The files left in a folder with no video. */
final class PlexmatchLeftoversTest extends PlexmatchDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->written([new PlexmatchLine('Season 02/S02E01.mkv', 1, 3)]);
    }

    public function testAFolderWithAVideoIsNotLeft(): void
    {
        self::assertSame([], $this->left(null));

        foreach (['Season 01/S01E01', 'Season 01/S01E02', 'Season 02/S02E01'] as $file) {
            unlink($this->folder . '/' . $file . '.mkv');
        }
        self::assertSame([], $this->left(null));

        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "'");
        rename($this->folder . '/Season 02/S02E02.mkv', $this->folder . '/Season 02/S02E02.srt');
        file_put_contents($this->folder . '/theme.mp3', 'x');
        self::assertSame([$this->folder], $this->left(null), 'Subtitles and a theme are no video.');
    }

    public function testTheRunsFoldersAndSeriesSayWhichAreLookedAt(): void
    {
        $this->leave();

        self::assertSame([$this->folder], $this->left([dirname($this->folder)]));
        self::assertSame([$this->folder], $this->left([$this->folder . '/']));
        self::assertSame([], $this->left([$this->folder . '/Season 01']));
        self::assertSame([], $this->left([]));
        self::assertSame([], $this->left(['/elsewhere']));

        // The series is at another folder now, and the file stayed.
        $this->exec("UPDATE media_titles SET title_path = '/tv/New' WHERE id = 1");
        self::assertSame([$this->folder], $this->left([], ['/tv/New']));
        self::assertSame([], $this->left([], ['/tv/Other']));
    }

    public function testOnlyTheAppsOwnFileCounts(): void
    {
        $this->leave();
        $this->exec('UPDATE plexmatch_files SET media_title_id = NULL');
        self::assertSame([$this->folder], $this->left(null), 'The title it was written for may be purged.');

        file_put_contents($this->folder . '/.plexmatch', "# mine\n");
        self::assertSame([], $this->left(null));
        unlink($this->folder . '/.plexmatch');
        self::assertSame([], $this->left(null));
    }

    public function testAFolderThatCannotBeReadIsTakenToHoldAVideo(): void
    {
        self::assertTrue($this->disk()->holdsVideo($this->folder . '/nothing'));

        $deep = $this->folder . '/empty';
        mkdir($deep . '/1/2/3', 0o777, true);
        self::assertFalse($this->disk()->holdsVideo($deep));
        self::assertTrue($this->disk()->holdsVideo($deep, 2));
    }

    /** A season whose disk is away reads as an empty folder, or as a link that leads nowhere. */
    public function testAFolderTheLibraryHoldsAVideoOfIsNotLeft(): void
    {
        $this->leave();
        $this->exec('UPDATE media_files SET deleted_at = NULL WHERE id = 202');
        self::assertSame([], $this->left(null));

        $this->exec("UPDATE media_files SET file_path = replace(file_path, '.mkv', '.srt'), file_extension = 'srt' WHERE id = 202");
        self::assertSame([$this->folder], $this->left(null), 'A subtitle is no video.');

        $this->exec("UPDATE media_files SET file_path = '" . $this->folder . " 2/S01E01.mkv', file_extension = 'mkv' WHERE id = 202");
        self::assertSame([$this->folder], $this->left(null), 'A folder whose name begins alike is another one.');
    }

    public function testALinkThatLeadsNowhereIsTakenToHoldAVideo(): void
    {
        $this->leave();
        if (!@symlink($this->folder . '/gone', $this->folder . '/Season 03')) {
            self::markTestSkipped('This system makes no links.');
        }

        self::assertSame([], $this->left(null));
    }

    private function leave(): void
    {
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "'");
        foreach (['Season 01/S01E01', 'Season 01/S01E02', 'Season 02/S02E01', 'Season 02/S02E02'] as $file) {
            unlink($this->folder . '/' . $file . '.mkv');
        }
    }

    /**
     * @param list<string>|null $folders
     * @param list<string> $titlePaths
     * @return list<string>
     * @phpstan-impure
     */
    private function left(?array $folders, array $titlePaths = []): array
    {
        return array_map(static fn(PlexmatchRecord $record): string => $record->folder, self::assertSucceeded((new PlexmatchLeftovers($this->records(), $this->disk(), $this->seriesRepository()))->among($folders, $titlePaths)));
    }
}
