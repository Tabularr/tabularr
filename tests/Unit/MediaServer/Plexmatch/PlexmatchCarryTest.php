<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\Library\Paths\TitlePathResolver;
use App\MediaServer\Plexmatch\PlexmatchCarry;
use App\MediaServer\Plexmatch\PlexmatchFolderMove;
use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Plexmatch\PlexmatchText;
use Tests\Support\PlexmatchDatabaseTest;

/** The file goes along when the app moves a whole series folder. */
final class PlexmatchCarryTest extends PlexmatchDatabaseTest
{
    private const array FILES = ['Season 01/S01E01.mkv', 'Season 01/S01E02.mkv', 'Season 02/S02E01.mkv', 'Season 02/S02E02.mkv'];

    private string $to;

    private string $text;

    protected function setUp(): void
    {
        parent::setUp();
        $this->to = dirname($this->folder) . '/Renamed Show';
        $this->written([new PlexmatchLine('Season 02/S02E01.mkv', 1, 3), new PlexmatchLine('Season 02/S02E02.mkv', 1, 4)]);
        $this->text = (string) $this->file();
    }

    public function testAWholeFolderIsPlanned(): void
    {
        self::assertEquals([$this->folder => new PlexmatchFolderMove($this->folder, $this->to, false)], $this->planned());
        self::assertEquals([$this->folder => new PlexmatchFolderMove($this->folder, $this->to, true)], $this->planned(links: [$this->folder]));
        self::assertTrue($this->planned(links: [dirname($this->folder)])[$this->folder]->byLink ?? null);
        self::assertFalse($this->planned(links: [$this->folder . '/Season 02'])[$this->folder]->byLink ?? null, 'A linked season leaves the series folder where it is.');
    }

    public function testAMoveThatTakesNoWholeSeriesIsNotPlanned(): void
    {
        self::assertSame([], $this->planned(array_slice(self::FILES, 0, 3)), 'One episode stays.');
        self::assertSame([], $this->carry()->plan(array_map(fn(string $file): array => ['oldPath' => $this->folder . '/' . $file, 'newPath' => $this->to . '/' . basename($file)], self::FILES), []), 'The files do not keep their places.');
        self::assertSame([], $this->planned(to: $this->folder), 'Nothing moves.');
        self::assertSame([], $this->planned(to: $this->folder . '/Season 01'), 'Not a title folder.');
        self::assertSame([], $this->carry()->plan([['oldPath' => '/loose.mkv', 'newPath' => '/other.mkv']], []));
    }

    public function testAFileThatIsNotTheAppsStays(): void
    {
        file_put_contents($this->folder . '/.plexmatch', $this->text . "ep: S09E09: mine.mkv\n");
        self::assertSame([], $this->planned());

        unlink($this->folder . '/.plexmatch');
        self::assertSame([], $this->planned());

        $this->exec('DELETE FROM plexmatch_files');
        self::assertSame([], $this->planned());
    }

    public function testAnotherFileOrAnotherSeriesInTheNewFolderIsLeftAlone(): void
    {
        $this->another();
        self::assertSame([], $this->planned());

        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "' WHERE id = 901");
        self::assertNotSame([], $this->planned(), 'A title outlives its files, and the folder it was in is free.');
        mkdir($this->to);
        self::assertNotSame([], $this->planned());
        file_put_contents($this->to . '/S01E01.mkv', 'video');
        self::assertSame([], $this->planned(), 'A video no scan has read yet.');
        unlink($this->to . '/S01E01.mkv');
        file_put_contents($this->to . '/.plexmatch', "# mine\n");
        self::assertSame([], $this->planned());
    }

    public function testTheNewFolderHasTheFileBeforeTheFirstVideo(): void
    {
        $made = self::assertSucceeded($this->carry()->begin($this->move()));

        self::assertSame([$this->to], $made);
        self::assertSame($this->text, file_get_contents($this->to . '/.plexmatch'));
        self::assertSame($this->text, $this->file(), 'The old folder keeps its own until its videos are gone.');
        self::assertSame([1, false, PlexmatchText::hash($this->text)], [$this->at($this->to)?->titleId, $this->at($this->to)?->readOwed, $this->at($this->to)?->hash]);
    }

    public function testTheOldFileGoesOnceNoVideoIsLeft(): void
    {
        $made = self::assertSucceeded($this->carry()->begin($this->move()));
        $this->carry()->finish($this->move(), $this->moveFiles(self::FILES), $made);

        self::assertNull($this->file());
        self::assertNull($this->record());
        self::assertSame($this->text, file_get_contents($this->to . '/.plexmatch'));
        self::assertNotNull($this->at($this->to));
    }

    public function testARunThatStoppedPartwayLeavesBothRightAndTheNextGoesOn(): void
    {
        $made = self::assertSucceeded($this->carry()->begin($this->move()));
        $this->carry()->finish($this->move(), $this->moveFiles(array_slice(self::FILES, 0, 3)), $made);
        self::assertSame($this->text, $this->file());
        self::assertSame($this->text, file_get_contents($this->to . '/.plexmatch'));

        // The upkeep took the lines of the files that left.
        $this->written([new PlexmatchLine('Season 02/S02E02.mkv', 1, 4)]);
        $this->exec("UPDATE media_files SET file_path = replace(file_path, '" . $this->folder . "/', '" . $this->to . "/') WHERE id <> 202");
        self::assertNotSame([], $this->planned(['Season 02/S02E02.mkv']), 'The file in the new folder is the app\'s own.');
        $again = self::assertSucceeded($this->carry()->begin($this->move()));
        self::assertSame([], $again);
        self::assertSame($this->text, file_get_contents($this->to . '/.plexmatch'), 'The lines of both are kept.');
        $this->carry()->finish($this->move(), $this->moveFiles(['Season 02/S02E02.mkv']), $again);

        self::assertNull($this->file());
        self::assertSame(['Season 02/S02E01.mkv', 'Season 02/S02E02.mkv'], array_map(static fn(PlexmatchLine $line): string => $line->path, $this->at($this->to)->lines ?? []));
    }

    public function testNothingStaysWhereNoFileArrived(): void
    {
        $made = self::assertSucceeded($this->carry()->begin($this->move()));
        $this->carry()->finish($this->move(), [], $made);

        self::assertDirectoryDoesNotExist($this->to);
        self::assertNull($this->at($this->to));
        self::assertSame($this->text, $this->file());
        self::assertNotNull($this->record());
    }

    public function testANameThatLandedShorterIsNamedSo(): void
    {
        $made = self::assertSucceeded($this->carry()->begin($this->move()));
        $moved = $this->moveFiles(self::FILES);
        rename($this->to . '/Season 02/S02E01.mkv', $this->to . '/Season 02/S02E0.mkv');
        $landed = array_map(static fn(array $one): array => ['oldPath' => $one['oldPath'], 'newPath' => str_replace('S02E01', 'S02E0', $one['newPath'])], $moved);
        $this->carry()->finish($this->move(), $landed, $made);

        self::assertStringContainsString("ep: S01E03: Season 02/S02E0.mkv\n", (string) file_get_contents($this->to . '/.plexmatch'));
        self::assertSame(PlexmatchText::hash((string) file_get_contents($this->to . '/.plexmatch')), $this->at($this->to)?->hash);
    }

    public function testAFolderMovedByItsLinkIsFollowed(): void
    {
        $move = new PlexmatchFolderMove($this->folder, $this->to, true);
        self::assertSame([], self::assertSucceeded($this->carry()->begin($move)));
        self::assertDirectoryDoesNotExist($this->to, 'The link could not take that name then.');
        rename($this->folder, $this->to);
        $this->carry()->finish($move, array_map(fn(string $file): array => ['oldPath' => $this->folder . '/' . $file, 'newPath' => $this->to . '/' . $file], self::FILES), []);

        self::assertNotNull($this->at($this->to));
        self::assertNull($this->record());
        self::assertSame($this->text, file_get_contents($this->to . '/.plexmatch'));
    }

    public function testAnEmptiedFileGoesAlongEmpty(): void
    {
        file_put_contents($this->folder . '/.plexmatch', '');
        self::assertSucceeded($this->records()->save(new PlexmatchRecord($this->folder, 1, PlexmatchState::Emptied, PlexmatchText::hash(''), [new PlexmatchLine('Season 02/S02E01.mkv', 1, 3)], 'tmdbAiring')));
        $made = self::assertSucceeded($this->carry()->begin($this->move()));
        $this->carry()->finish($this->move(), $this->moveFiles(self::FILES), $made);

        self::assertSame('', file_get_contents($this->to . '/.plexmatch'));
        self::assertSame(PlexmatchState::Emptied, $this->at($this->to)?->state);
        self::assertNull($this->file());
    }

    public function testAFileChangedSinceTheRunBeganStays(): void
    {
        $made = self::assertSucceeded($this->carry()->begin($this->move()));
        file_put_contents($this->folder . '/.plexmatch', "# mine\n");
        $this->carry()->finish($this->move(), $this->moveFiles(self::FILES), $made);

        self::assertSame("# mine\n", $this->file());
        self::assertSame([], self::assertSucceeded($this->carry()->begin($this->move())), 'And it does not go along later.');
    }

    /** A run of hundreds of series comes to this one hours after it was planned. */
    public function testAFileSomeoneWroteInTheNewFolderSinceStays(): void
    {
        self::assertNotSame([], $this->planned());
        mkdir($this->to);
        file_put_contents($this->to . '/.plexmatch', "# Sonarr's\n");

        self::assertSame([], self::assertSucceeded($this->carry()->begin($this->move())));
        $this->carry()->finish($this->move(), $this->moveFiles(self::FILES), []);

        self::assertSame("# Sonarr's\n", file_get_contents($this->to . '/.plexmatch'));
        self::assertNull($this->at($this->to));
        self::assertSame($this->text, $this->file(), 'The old folder keeps its own.');
    }

    public function testAFileSomeoneWroteOverTheNewOneIsForgotten(): void
    {
        $made = self::assertSucceeded($this->carry()->begin($this->move()));
        file_put_contents($this->to . '/.plexmatch', "# mine
");
        $this->carry()->finish($this->move(), $this->moveFiles(self::FILES), $made);

        self::assertSame("# mine
", file_get_contents($this->to . '/.plexmatch'));
        self::assertNull($this->at($this->to));
    }

    public function testAnotherSeriesThatCameToTheNewFolderSinceGetsNoFile(): void
    {
        $this->another();

        self::assertSame([], self::assertSucceeded($this->carry()->begin($this->move())));
        self::assertFileDoesNotExist($this->to . '/.plexmatch');
    }

    public function testAFileThatWasMovedByHandBeforeGoesAlongAndLeavesNothing(): void
    {
        $before = dirname($this->folder) . '/Before';
        $this->exec("UPDATE plexmatch_files SET folder_path = '" . $before . "'");

        $made = self::assertSucceeded($this->carry()->begin($this->move()));
        $this->carry()->finish($this->move(), $this->moveFiles(self::FILES), $made);

        self::assertSame($this->text, file_get_contents($this->to . '/.plexmatch'));
        self::assertNull($this->file());
        self::assertSame([$this->to], array_column($this->rows('SELECT folder_path FROM plexmatch_files'), 'folder_path'));
    }

    public function testNothingStaysInAFolderThatWasThereWhereNoFileArrived(): void
    {
        mkdir($this->to);
        self::assertSame([], self::assertSucceeded($this->carry()->begin($this->move())));
        $this->carry()->finish($this->move(), [], []);

        self::assertFileDoesNotExist($this->to . '/.plexmatch');
        self::assertNull($this->at($this->to));
        self::assertDirectoryExists($this->to);
    }

    public function testTheNewFileStaysWhereAVideoCameByAnotherWay(): void
    {
        $made = self::assertSucceeded($this->carry()->begin($this->move()));
        file_put_contents($this->to . '/S02E01.mkv', 'video');
        $this->carry()->finish($this->move(), [], $made);

        self::assertSame($this->text, file_get_contents($this->to . '/.plexmatch'));
        self::assertNotNull($this->at($this->to));
    }

    /** A season whose disk is away reads as an empty folder, and its files were not moved. */
    public function testTheOldFileStaysWhileTheLibraryHoldsAVideoThere(): void
    {
        $made = self::assertSucceeded($this->carry()->begin($this->move()));
        $moved = $this->moveFiles(array_slice(self::FILES, 0, 3));
        rename($this->folder . '/' . self::FILES[3], dirname($this->folder) . '/away.mkv');
        $this->carry()->finish($this->move(), $moved, $made);

        self::assertSame($this->text, $this->file());
        self::assertNotNull($this->record());
    }

    /** Another series with a video in the new folder. */
    private function another(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Other', '" . $this->to . "', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (901, 2, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (901, 901, '" . $this->to . "/S01E01.mkv', 'S01E01', 'mkv', 1, 1, '" . self::NOW . "')");
    }

    /**
     * @param list<string> $files
     * @param list<string> $links
     * @return array<string, PlexmatchFolderMove>
     * @phpstan-impure
     */
    private function planned(array $files = self::FILES, ?string $to = null, array $links = []): array
    {
        $to ??= $this->to;

        return $this->carry()->plan(array_map(fn(string $file): array => ['oldPath' => $this->folder . '/' . $file, 'newPath' => $to . '/' . $file], $files), $links);
    }

    /**
     * @param list<string> $files
     * @return list<array{oldPath: string, newPath: string}>
     */
    private function moveFiles(array $files): array
    {
        $moved = [];
        foreach ($files as $file) {
            if (!is_dir(dirname($this->to . '/' . $file))) {
                mkdir(dirname($this->to . '/' . $file), 0o777, true);
            }
            rename($this->folder . '/' . $file, $this->to . '/' . $file);
            $moved[] = ['oldPath' => $this->folder . '/' . $file, 'newPath' => $this->to . '/' . $file];
            $this->exec("UPDATE media_files SET file_path = '" . $this->to . '/' . $file . "' WHERE file_path = '" . $this->folder . '/' . $file . "'");
        }

        return $moved;
    }

    private function move(): PlexmatchFolderMove
    {
        return new PlexmatchFolderMove($this->folder, $this->to, false);
    }

    private function at(string $folder): ?PlexmatchRecord
    {
        return self::assertSucceeded($this->records()->find($folder));
    }

    private function carry(): PlexmatchCarry
    {
        $root = dirname($this->folder);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static fn(string $path): string => str_starts_with($path, $root . '/') ? $root . '/' . explode('/', substr($path, strlen($root) + 1))[0] : '');

        return new PlexmatchCarry($this->finder(), $this->records(), $this->decider(), $this->seriesRepository(), $this->disk(), $titles, $this->handler(), $this->logger);
    }
}
