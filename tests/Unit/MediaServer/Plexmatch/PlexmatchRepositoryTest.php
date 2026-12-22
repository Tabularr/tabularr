<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchSeriesRepository;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\PlexmatchDatabaseTest;

/** What is kept of a file, and which series a run's save of watch history names. */
final class PlexmatchRepositoryTest extends PlexmatchDatabaseTest
{
    public function testARecordIsKeptReplacedAndForgotten(): void
    {
        self::assertNull($this->record());
        $this->written([new PlexmatchLine('a.mkv', 1, 2)], true);
        self::assertSame([true, self::NOW], [$this->record()?->readOwed, $this->record()?->writtenAt]);
        $this->written([new PlexmatchLine('b.mkv', 1, 2)]);
        self::assertSame(['b.mkv', false], [$this->record()?->lines[0]->path, $this->record()?->readOwed]);
        self::assertSucceeded($this->records()->forget($this->folder));
        self::assertNull($this->record());
    }

    public function testASaveNamesTheSeriesARunMayChange(): void
    {
        self::assertSame(['plex-1' => [900 => 'Some Show']], $this->remoteTitles());

        $this->exec("UPDATE metadataprovider_titles SET episode_order = 'aired'");
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 1]));
        self::assertSame([], $this->remoteTitles(), 'A series that fits Aired gets no file.');

        $this->written([]);
        self::assertSame(['plex-1' => [900 => 'Some Show']], $this->remoteTitles(), 'One that has a file may lose it.');

        $this->exec('UPDATE media_titles SET release_year = 2019');
        self::assertSame(['plex-1' => [900 => 'Some Show (2019)']], $this->remoteTitles());

        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        self::assertSame([], $this->remoteTitles());
    }

    public function testTheVideosAreReadWithTheNumbersTheirNamesState(): void
    {
        $this->episode(2, 3, 'S02E03-E04.mkv');
        $this->episode(1, 9, 'Some Show - 009.mkv');
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (900, 101, '" . $this->folder . "/Season 01/S01E01.en.srt', 'S01E01.en', 'srt', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (901, 102, '/elsewhere/S01E02.mkv', 'S01E02', 'mkv', 1, 1, '" . self::NOW . "')");
        $series = self::assertSucceeded($this->decider()->seriesAt($this->folder));
        self::assertInstanceOf(\App\MediaServer\Plexmatch\PlexmatchSeries::class, $series);

        $files = [];
        foreach (self::assertSucceeded($this->seriesRepository()->files($series)) as $file) {
            $files[$file->path] = [$file->ownPlaces, $file->named, $file->holdsOneEpisode()];
        }

        self::assertSame([['1:1'], true, true], $files['Season 01/S01E01.mkv']);
        self::assertSame([['2:3', '2:4'], true, false], $files['Season 02/S02E03-E04.mkv']);
        self::assertSame([['1:9'], false, true], $files['Season 01/Some Show - 009.mkv']);
        self::assertCount(6, $files, 'A subtitle and a file outside the folder are none of its videos.');
    }

    public function testAPathBelowTheFolder(): void
    {
        self::assertSame('Season 01/a.mkv', PlexmatchSeriesRepository::below('/tv/Show/', '/tv/Show/Season 01/a.mkv'));
        self::assertSame('', PlexmatchSeriesRepository::below('/tv/Show', '/tv/Show 2/a.mkv'));
        self::assertSame('', PlexmatchSeriesRepository::below('/tv/Show', '/tv/Show'));
    }

    /** @return array<string, array<array-key, string>> */
    private function remoteTitles(): array
    {
        return self::assertSucceeded($this->seriesRepository()->remoteTitles([$this->folder, '/tv/Nothing']));
    }
}
