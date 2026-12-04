<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchStatus;
use Tests\Support\PlexmatchDatabaseTest;

/** What the Order tab knows of a series' file, with no server asked. */
final class PlexmatchStatusTest extends PlexmatchDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->plex->answers = false;
    }

    public function testASeriesWithNoFileSaysNothing(): void
    {
        self::assertNull(self::assertSucceeded($this->plexmatchStatus()->of(1)));
    }

    public function testAFileWhoseNameIsNewHasNoLineYet(): void
    {
        $this->written([new PlexmatchLine('Season 02/S02E01.mkv', 1, 3), new PlexmatchLine('Season 02/S02E02.mkv', 1, 4)]);
        self::assertSame([], self::assertSucceeded($this->plexmatchStatus()->of(1))['missing'] ?? null);

        $this->renameFile(201, 'S02E01 [1080p].mkv');
        self::assertSame(['Season 02/S02E01 [1080p].mkv'], self::assertSucceeded($this->plexmatchStatus()->of(1))['missing'] ?? null);
    }

    public function testALineWhoseFileIsGoneMissesNothing(): void
    {
        $this->written([new PlexmatchLine('Season 02/S02E01.mkv', 1, 3), new PlexmatchLine('Season 02/S02E02.mkv', 1, 4), new PlexmatchLine('Season 02/old.mkv', 1, 5)]);

        self::assertSame([], self::assertSucceeded($this->plexmatchStatus()->of(1))['missing'] ?? null);
    }

    public function testAFileThatCameAlongWithAMovedFolderCounts(): void
    {
        $this->written([new PlexmatchLine('Season 02/S02E01.mkv', 1, 3), new PlexmatchLine('Season 02/S02E02.mkv', 1, 4)]);
        $moved = dirname($this->folder) . '/Moved Show';
        $this->exec("UPDATE media_titles SET title_path = '{$moved}' WHERE id = 1");
        self::assertSame(-1, $this->lines(), 'The file stayed in the old folder.');

        rename($this->folder, $moved);
        self::assertSame(2, $this->lines());
    }

    /** How many lines the tab knows of, -1 for no file. */
    private function lines(): int
    {
        $found = self::assertSucceeded($this->plexmatchStatus()->of(1));

        return $found === null ? -1 : count($found['record']->lines);
    }

    private function plexmatchStatus(): PlexmatchStatus
    {
        return new PlexmatchStatus($this->records(), $this->decider(), $this->readers(), $this->finder());
    }
}
