<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Core\Utils\RowCast;
use App\Nfo\Reading\NfoBlock;
use App\Nfo\Reading\NfoParser;
use App\Nfo\Reading\NfoState;
use App\Nfo\Writing\NfoMark;
use App\Nfo\Writing\NfoPlanKind;
use App\Nfo\Writing\NfoVideoRefusal;
use App\Nfo\Writing\NfoWriteOptions;
use App\Nfo\Writing\NfoWritten;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FileTransferFactory;
use Tests\Support\FixedInstallationId;
use Tests\Support\NfoWriterDatabaseTest;

/** What is written into NFO files, whose files are left alone, and what is remembered of them. */
final class NfoWriterTest extends NfoWriterDatabaseTest
{
    public function testASeriesFileHoldsTheMergedValues(): void
    {
        $this->sonarr("Wash & Zoe say \"<hello>\".\nThen they leave.");
        $this->insert('mediaserver_volumes', ['media_volume_id' => 11, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 's', 'guid' => 'plex://season/1', 'title' => 'The First', 'summary_id' => $this->summary('All of it.')]);
        $this->credit('actor', 'Nathan Fillion', 'Mal');
        $this->credit('director', 'Joss Whedon');
        $this->credit('writer', 'Tim Minear');

        $plan = $this->planSeries();
        self::assertSame(NfoPlanKind::Create, $plan->kind);
        $this->write($plan);

        $block = $this->block($this->seriesFile());
        self::assertSame('Firefly', $block->title);
        self::assertSame("Wash & Zoe say \"<hello>\".\nThen they leave.", $block->plot);
        self::assertSame([78874, 1437, 'tt0303461'], [(int) $block->ids->tvdb, (int) $block->ids->tmdb, $block->ids->imdb]);
        self::assertSame(['2002-09-20', 2002, 'Ended', ['FOX'], ['Drama', 'Science Fiction'], 45], [$block->releaseDate, $block->year, $block->status, $block->studios, $block->genres, $block->runtimeMinutes]);
        self::assertSame(9.0, $block->ratings['imdb'] ?? null);
        self::assertSame([1 => 'The First'], $block->seasonNames);
        self::assertSame([1 => 'All of it.'], $block->seasonPlots);
        self::assertSame(['Nathan Fillion', 'Mal'], [$block->actors[0]->name ?? '', $block->actors[0]->role ?? '']);
        self::assertSame(['Joss Whedon', 'Tim Minear'], [$block->directors[0]->name ?? '', $block->writers[0]->name ?? '']);
        self::assertFalse($block->locked);
        $bytes = (string) file_get_contents($this->seriesFile());
        self::assertTrue(NfoMark::holds($bytes, FixedInstallationId::ID, FixedInstallationId::PLACE));
        self::assertStringContainsString('<uniqueid type="tvdb" default="true">78874</uniqueid>', $bytes);
        self::assertStringNotContainsString("\r", $bytes);
    }

    /** Jellyfin and Emby give a time with a day, and a day is all the tag holds. */
    public function testADateIsADay(): void
    {
        $this->sonarr();
        $this->exec("UPDATE mediamanager_entries SET release_date = '2002-12-20 21:19:48' WHERE media_entry_id = 21");

        $plan = $this->planEpisode();
        $this->write($plan);

        self::assertStringContainsString('<aired>2002-12-20</aired>', (string) file_get_contents($this->episodeFile()));
    }

    public function testAMoviesFileIsNamedAfterItsVideoOrItsFolder(): void
    {
        $this->insert('mediamanager_titles', ['media_title_id' => 2, 'connection_id' => 5, 'service' => 'radarr', 'title' => 'Alien', 'year' => 1979, 'tmdb_id' => 348, 'imdb_id' => 'tt0078748', 'collection' => 'Alien Collection', 'duration' => 7020]);
        $video = $this->movie . '/Alien (1979).mkv';

        $plan = $this->planVideo($video);
        self::assertSame($this->movie . '/Alien (1979).nfo', $plan->target->path);
        $this->write($plan);
        $block = $this->block($this->movie . '/Alien (1979).nfo');
        self::assertSame(['Alien', 348, 'Alien Collection', 117], [$block->title, (int) $block->ids->tmdb, $block->setName, $block->runtimeMinutes]);
        self::assertStringContainsString('<uniqueid type="tmdb" default="true">348</uniqueid>', (string) file_get_contents($this->movie . '/Alien (1979).nfo'));

        $inFolder = self::value($this->targets()->ofVideo($video, true));
        self::assertSame([$this->movie . '/movie.nfo', $this->movie . '/Alien (1979).nfo'], array_column($inFolder, 'path'), 'The file of the other name is kept up to date, because a player reads one of the two.');
        file_put_contents($this->movie . '/Alien (1979).nfo', '<movie/>');
        self::assertSame([$this->movie . '/movie.nfo'], array_column(self::value($this->targets()->ofVideo($video, true)), 'path'));
    }

    public function testALooseMovieAlwaysHasTheNameOfItsVideo(): void
    {
        $loose = dirname($this->movie) . '/Brazil (1985).mkv';
        $this->insert('media_titles', ['id' => 3, 'title' => 'Brazil', 'title_path' => $loose, 'kind' => 'movie']);
        $this->insert('media_items', ['id' => 60, 'media_title_id' => 3, 'kind' => 'media']);
        $this->mediaFile(60, $loose);

        self::assertSame([dirname($this->movie) . '/Brazil (1985).nfo'], array_column(self::value($this->targets()->ofVideo($loose, true)), 'path'));
    }

    public function testAFileOfSeveralEpisodesHoldsABlockForEach(): void
    {
        $this->sonarr();
        $video = $this->video('Firefly (2002) - S01E01-E02.mkv', [1, 2]);

        $plan = $this->planVideo($video);
        $this->write($plan);

        $document = NfoParser::parse((string) file_get_contents($plan->target->path));
        self::assertSame(NfoState::Read, $document->state);
        self::assertSame([[1, 1, 'Serenity', '2002-12-20'], [1, 2, 'The Train Job', '2002-09-20']], array_map(
            static fn(NfoBlock $block): array => [$block->seasonNumber, $block->episodeNumber, $block->title, $block->releaseDate],
            $document->blocks,
        ));
        self::assertSame(1, substr_count((string) file_get_contents($plan->target->path), '<?xml'), 'Plex reads nothing of a file with a declaration before each block.');
    }

    public function testAVideoWithoutNumbersAnExtraAndAnAlbumHaveNone(): void
    {
        $this->insert('media_items', ['id' => 70, 'media_title_id' => 1, 'kind' => 'media']);
        $refusal = null;
        self::assertSame([], self::value($this->targets()->ofVideo($this->mediaFile(70, $this->show . '/Season 01/Extra.mkv'), false, $refusal)));
        self::assertSame(NfoVideoRefusal::NoNumbers, $refusal);

        $this->insert('media_title_extras', ['id' => 71, 'media_title_id' => 2, 'extra_key' => 'trailer']);
        $this->insert('media_items', ['id' => 71, 'media_title_id' => 2, 'kind' => 'extra', 'extra_key' => 'trailer', 'media_title_extra_id' => 71]);
        self::assertSame([], self::value($this->targets()->ofVideo($this->mediaFile(71, $this->movie . '/Alien (1979)-trailer.mkv'), false, $refusal)));
        self::assertSame(NfoVideoRefusal::NotCovered, $refusal);

        self::assertSame([], self::value($this->targets()->ofVideo($this->show . '/Season 01/unknown.mkv', false, $refusal)));
        self::assertSame(NfoVideoRefusal::NotCovered, $refusal);
        self::assertNull(self::value($this->targets()->series($this->movie)), 'A movie has no series file.');
    }

    public function testASecondRunWritesNothingAndAChangedValueWritesOnlyItsFile(): void
    {
        $this->sonarr();
        $this->write($this->planSeries());
        $this->write($this->planEpisode());
        self::assertSame(NfoPlanKind::Same, $this->planSeries()->kind);
        self::assertSame(NfoPlanKind::Same, $this->planEpisode()->kind);
        $before = $this->rows('SELECT * FROM nfo_files');
        $this->write($this->planSeries());
        self::assertSame($before, $this->rows('SELECT * FROM nfo_files'), 'A file that says the same is recorded once.');

        $this->exec("UPDATE mediamanager_titles SET studio = 'Mutant Enemy'");
        $plan = $this->planSeries();
        self::assertSame(NfoPlanKind::Change, $plan->kind);
        self::assertSame(['added' => [], 'changed' => ['studio'], 'removed' => [], 'kept' => []], $plan->differences());
        self::assertSame(NfoPlanKind::Same, $this->planEpisode()->kind);
        self::assertSame('', $this->write($plan), 'A file Tabularr wrote does not go to the trash.');
        self::assertSame([], glob($this->trash . '/*'));
    }

    /** A plan reads, and neither the disk nor the database changes until it is carried out. */
    public function testAPlanWritesNothing(): void
    {
        $this->sonarr();
        $changes = $this->db->querySingle('SELECT total_changes()');

        self::assertSame(NfoPlanKind::Create, $this->planSeries()->kind);
        self::assertSame(NfoPlanKind::Create, $this->planEpisode()->kind);

        self::assertSame($changes, $this->db->querySingle('SELECT total_changes()'));
        self::assertFileDoesNotExist($this->seriesFile());
    }

    public function testAFileSomebodyElseWroteIsLeftAlone(): void
    {
        $this->sonarr();
        $theirs = (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/Nfo/sonarr-tvshow.nfo');
        file_put_contents($this->seriesFile(), $theirs);

        $plan = $this->planSeries();
        self::assertSame(NfoPlanKind::SomeoneElses, $plan->kind);
        $this->write($plan);
        self::assertSame($theirs, file_get_contents($this->seriesFile()));
    }

    public function testAFileSomebodyEditedSinceIsTheirs(): void
    {
        $this->sonarr();
        $this->write($this->planSeries());
        $edited = str_replace('<title>Firefly</title>', '<title>My Firefly</title>', (string) file_get_contents($this->seriesFile()));
        file_put_contents($this->seriesFile(), $edited);

        $plan = $this->planSeries();
        self::assertSame(NfoPlanKind::SomeoneElses, $plan->kind);
        $this->write($plan);

        self::assertSame($edited, file_get_contents($this->seriesFile()));
        self::assertSame([['theirs' => 1]], $this->rows('SELECT content_hash <> written_hash AS theirs FROM nfo_files'), 'A server that reads it repeats no file of Tabularr.');
    }

    public function testAReplacedFileIsInTheTrashFirst(): void
    {
        $this->sonarr();
        file_put_contents($this->seriesFile(), '<tvshow><title>Wrong</title><thumb>x</thumb></tvshow>');

        $plan = $this->planSeries(new NfoWriteOptions(replacesOthers: true));
        self::assertSame(NfoPlanKind::Replace, $plan->kind);
        self::assertSame(['thumb'], $plan->differences()['removed']);
        self::assertContains('title', $plan->differences()['changed']);
        $trashed = $this->write($plan);

        self::assertSame('<tvshow><title>Wrong</title><thumb>x</thumb></tvshow>', file_get_contents($trashed));
        self::assertSame('Firefly', $this->block($this->seriesFile())->title);
    }

    /** @param string $lock the file's content */
    #[DataProvider('locks')]
    public function testALockedFileStaysUnderEveryOption(string $lock): void
    {
        $this->sonarr();
        file_put_contents($this->seriesFile(), $lock);

        $plan = $this->planSeries(new NfoWriteOptions(replacesOthers: true));
        self::assertSame(NfoPlanKind::Locked, $plan->kind);
        $this->write($plan);
        self::assertSame($lock, file_get_contents($this->seriesFile()));
        self::assertSame([], glob($this->trash . '/*'));
    }

    /** @return \Iterator<string, array{string}> */
    public static function locks(): \Iterator
    {
        yield 'lockdata' => ['<tvshow><title>Mine</title><lockdata>true</lockdata></tvshow>'];
        yield 'some fields' => ['<tvshow><title>Mine</title><lockedfields>Name|Overview</lockedfields></tvshow>'];
        yield 'tinyMediaManager' => ['<tvshow><title>Mine</title><tmm_locked>true</tmm_locked></tvshow>'];
        yield 'a broken file' => ['<tvshow><title>Mine<lockdata> True </lockdata></tvshow>'];
    }

    public function testWhatIsNoRegularFileStays(): void
    {
        $this->sonarr();
        mkdir($this->seriesFile());

        self::assertSame(NfoPlanKind::NotAFile, $this->planSeries(new NfoWriteOptions(replacesOthers: true))->kind);

        rmdir($this->seriesFile());
        file_put_contents($this->seriesFile(), str_repeat('x', 1_048_577));
        self::assertSame(NfoPlanKind::NotAFile, $this->planSeries(new NfoWriteOptions(replacesOthers: true))->kind);
    }

    public function testALostDatabaseDoesNotOrphanTheFiles(): void
    {
        $this->sonarr();
        $this->write($this->planSeries());
        $this->write($this->planEpisode());
        $this->exec('DELETE FROM nfo_entries');
        $this->exec('DELETE FROM nfo_files');

        $same = $this->planSeries();
        self::assertSame(NfoPlanKind::Same, $same->kind);
        $this->write($same);
        self::assertSame([['mine' => 1]], $this->rows('SELECT written_hash = content_hash AS mine FROM nfo_files'));

        $this->exec("UPDATE mediamanager_entries SET title = 'Pilot' WHERE media_entry_id = 21");
        $changed = $this->planEpisode();
        self::assertSame(NfoPlanKind::Change, $changed->kind);
        $this->write($changed);
        self::assertSame('Pilot', $this->block($this->episodeFile())->title);
    }

    /** Another app may rename a video and take its NFO file along without Tabularr. */
    public function testAMovedFileIsKnownByItsBytes(): void
    {
        $this->sonarr();
        $this->insert('mediaserver_titles', ['id' => 5, 'media_title_id' => 1, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'p', 'guid' => 'plex://show/1', 'tagline' => 'Out here.']);
        $this->write($this->planSeries());
        rename($this->seriesFile(), $this->show . '/Season 01/moved.nfo');
        $record = self::value($this->written()->find($this->show . '/Season 01/moved.nfo', hash('xxh128', (string) file_get_contents($this->show . '/Season 01/moved.nfo'), true)));

        self::assertInstanceOf(NfoWritten::class, $record);
        self::assertSame(['plex', 'servarr'], [$record->sources['']['tagline'] ?? null, $record->sources['']['title'] ?? null]);
        self::assertSame(['' => 'tvdb:78874'], $record->pins);
    }

    public function testAFileKeepsTheIdItWasFirstWrittenWith(): void
    {
        $this->sonarr();
        $this->write($this->planSeries());
        $this->exec('UPDATE mediamanager_titles SET tvdb_id = 999');

        $plan = $this->planSeries();
        self::assertSame(NfoPlanKind::Same, $plan->kind);
        self::assertSame(['tvdb'], $plan->keptPins());

        $changed = $this->planSeries(new NfoWriteOptions(writesChangedIds: true));
        self::assertSame(['uniqueid:tvdb'], $changed->differences()['changed']);
        $this->write($changed);
        self::assertStringContainsString('<uniqueid type="tvdb" default="true">999</uniqueid>', (string) file_get_contents($this->seriesFile()));
        self::assertSame([['pinned_id' => 'tvdb:999']], $this->rows('SELECT pinned_id FROM nfo_files'));
    }

    public function testAReplacedFilesIdIsKeptWhereItIsTheTitles(): void
    {
        $this->sonarr();
        file_put_contents($this->seriesFile(), '<tvshow><title>T</title><uniqueid type="tmdb" default="true">1437</uniqueid></tvshow>');
        $this->write($this->planSeries(new NfoWriteOptions(replacesOthers: true)));
        self::assertStringContainsString('<uniqueid type="tmdb" default="true">1437</uniqueid>', (string) file_get_contents($this->seriesFile()), 'Plex knows the show by that id.');

        file_put_contents($this->episodeFile(), '<episodedetails><title>T</title><season>1</season><episode>1</episode><uniqueid type="tvdb" default="true">5</uniqueid></episodedetails>');
        $this->write($this->planEpisode(1, new NfoWriteOptions(replacesOthers: true)));
        self::assertStringNotContainsString('uniqueid', (string) file_get_contents($this->episodeFile()), 'Nothing says that the id is the episode\'s own.');
    }

    /** Only an id that is sure to be the episode's own is written, and one two episodes hold is none's. */
    public function testAnEpisodesIdIsItsOwnOrNone(): void
    {
        $this->sonarr();
        $this->insert('metadataprovider_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'provider_id' => '1437', 'match_kind' => 'source_id', 'episodes_fetched_at' => self::NOW]);
        foreach ([1 => ['297989', 'sure'], 2 => ['297990', 'review']] as $number => [$id, $state]) {
            $this->insert('metadataprovider_entries', ['media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'season_number' => 1, 'episode_number' => $number, 'position' => 1, 'provider_id' => $id, 'name' => 'E' . $number, 'fetched_at' => self::NOW, 'directors_json' => '["Director ' . $number . '"]']);
            $this->insert('metadataprovider_entry_matches', ['media_entry_id' => 20 + $number, 'service' => 'themoviedb', 'state' => $state, 'provider_id' => $id, 'joined' => 1]);
            // Plex gives the show's own id to each episode that has none.
            $this->insert('mediaserver_entries', ['media_entry_id' => 20 + $number, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'e' . $number, 'guid' => 'plex://episode/' . $number, 'tvdb_id' => 78874]);
        }

        $first = $this->planEpisode();
        self::assertSame('tmdb:297989', $first->blocks[0]->pin);
        self::assertArrayNotHasKey('uniqueid:tvdb', $first->blocks[0]->after);
        self::assertSame('Director 1', $first->blocks[0]->after['director']->shown());
        self::assertSame('themoviedb', $first->blocks[0]->after['director']->source);
        self::assertSame('', $this->planEpisode(2)->blocks[0]->pin);
    }

    /**
     * A media server's ids of an episode are written only where a sure match agrees with one of them and
     * none differs, because the wrong episode guard marks a file only where its id, name, and date all disagree.
     */
    public function testAServersEpisodeIdsAreWrittenOnlyWhereASureMatchAgrees(): void
    {
        $this->sonarr();
        $this->insert('metadataprovider_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'provider_id' => '1437', 'match_kind' => 'source_id', 'episodes_fetched_at' => self::NOW]);
        foreach ([1 => ['297989', 'sure'], 2 => ['297990', 'review']] as $number => [$id, $state]) {
            $this->insert('metadataprovider_entries', ['media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'season_number' => 1, 'episode_number' => $number, 'position' => 1, 'provider_id' => $id, 'name' => 'E' . $number, 'fetched_at' => self::NOW]);
            $this->insert('metadataprovider_entry_matches', ['media_entry_id' => 20 + $number, 'service' => 'themoviedb', 'state' => $state, 'provider_id' => $id, 'joined' => 1]);
        }
        $this->insert('mediaserver_entries', ['media_entry_id' => 21, 'connection_id' => 3, 'service' => 'jellyfin', 'remote_library_id' => 'l', 'remote_id' => 'j1', 'tmdb_id' => 297989, 'tvdb_id' => 297001, 'imdb_id' => 'tt0579539']);
        $this->insert('mediaserver_entries', ['media_entry_id' => 22, 'connection_id' => 3, 'service' => 'jellyfin', 'remote_library_id' => 'l', 'remote_id' => 'j2', 'tmdb_id' => 297990, 'tvdb_id' => 297002, 'imdb_id' => 'tt0579540']);
        $this->insert('mediaserver_entries', ['media_entry_id' => 21, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'p1', 'guid' => 'plex://episode/1', 'tmdb_id' => 555, 'tvdb_id' => 556]);

        $agreed = $this->planEpisode()->blocks[0]->after;
        self::assertSame(['297989', '297001', 'tt0579539'], [$agreed['uniqueid:tmdb']->shown(), $agreed['uniqueid:tvdb']->shown(), $agreed['uniqueid:imdb']->shown()], 'Jellyfin agrees with the sure match. Plex differs, so it gives none.');
        self::assertSame([], array_values(array_filter(array_keys($this->planEpisode(2)->blocks[0]->after), static fn(string $name): bool => str_starts_with($name, 'uniqueid:'))), 'No sure match holds the second episode.');
    }

    public function testAProviderLeftOutGivesWayToTheNextSource(): void
    {
        $this->insert('metadataprovider_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'provider_id' => '1437', 'match_kind' => 'source_id', 'title' => 'Firefly TMDB', 'tagline' => 'Their line.', 'tmdb_id' => 1437, 'summary_id' => $this->summary('Their plot.')]);
        $this->insert('mediaserver_titles', ['id' => 5, 'media_title_id' => 1, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'p', 'guid' => 'plex://show/1', 'summary_id' => $this->summary('Plex plot.')]);
        $this->credit('actor', 'Nathan Fillion', 'Mal', 4);
        $this->merged();
        $this->write($this->planSeries());
        self::assertSame(['Firefly TMDB', 'Plex plot.', 'Their line.'], [$this->block($this->seriesFile())->title, $this->block($this->seriesFile())->plot, $this->block($this->seriesFile())->tagline]);

        $this->write($this->planSeries(new NfoWriteOptions(without: ['themoviedb'])));

        $block = $this->block($this->seriesFile());
        self::assertSame(['Firefly', 'Plex plot.', null, null, []], [$block->title, $block->plot, $block->tagline, $block->ids->tmdb, $block->actors], 'The title is what the folder says.');
        self::assertStringNotContainsString('themoviedb', RowCast::string($this->rows('SELECT written_sources_json FROM nfo_files')[0]['written_sources_json'] ?? null));
    }

    public function testAWriteThatFailsLeavesTheFileAndTheTrashAsTheyWere(): void
    {
        $this->sonarr();
        file_put_contents($this->seriesFile(), '<tvshow><title>Theirs</title></tvshow>');
        $writer = $this->writer(FileTransferFactory::readOnlyUnder($this->show));
        $plan = $this->planSeries(new NfoWriteOptions(replacesOthers: true), $writer);

        self::assertTrue($writer->carryOut($plan)->isFailure());
        self::assertSame('<tvshow><title>Theirs</title></tvshow>', file_get_contents($this->seriesFile()));
        self::assertSame([], glob($this->trash . '/*'));
        self::assertSame([], $this->rows('SELECT * FROM nfo_files WHERE written_hash IS NOT NULL'));
    }

    public function testAFileThatChangedAfterItWasPlannedStays(): void
    {
        $this->sonarr();
        $plan = $this->planSeries();
        file_put_contents($this->seriesFile(), '<tvshow><title>Theirs</title></tvshow>');

        self::assertTrue($this->writer()->carryOut($plan)->isFailure());
        self::assertSame('<tvshow><title>Theirs</title></tvshow>', file_get_contents($this->seriesFile()));
    }

    /** A replaced file's values leave the tables, and the title owes a merge. */
    public function testTheValuesOfAReplacedFileLeave(): void
    {
        $this->sonarr();
        file_put_contents($this->seriesFile(), '<tvshow><title>Theirs</title></tvshow>');
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, content_hash, state_kind, read_owed, created_at, updated_at)
            VALUES (1, '" . $this->seriesFile() . "', 'series', 1, 1, 1, x'01', 'read', 0, 'n', 'n')");
        $this->insert('nfo_titles', ['nfo_file_id' => 1, 'media_title_id' => 1, 'is_winner' => 1, 'title' => 'Theirs']);

        $this->write($this->planSeries(new NfoWriteOptions(replacesOthers: true)));

        self::assertSame([['title' => 'Firefly', 'is_winner' => 0]], $this->rows('SELECT title, is_winner FROM nfo_titles'));
        self::assertSame([['id' => 1, 'mine' => 1, 'status_json' => '["written"]', 'deleted_at' => null]], $this->rows('SELECT id, written_hash = content_hash AS mine, status_json, deleted_at FROM nfo_files'));
        self::assertSame([['media_title_id' => 1]], $this->rows('SELECT media_title_id FROM media_title_owed_merges'));
    }

    public function testTextThatIsNotXmlIsWrittenAsItCanBeRead(): void
    {
        $this->sonarr('Bell' . chr(7) . ' and a broken ' . chr(0xE9) . ' byte & <tag> ]]> "quoted"');
        $this->write($this->planSeries());

        self::assertSame("Bell and a broken \u{FFFD} byte & <tag> ]]> \"quoted\"", $this->block($this->seriesFile())->plot);
    }

    private function block(string $path): NfoBlock
    {
        $document = NfoParser::parse((string) file_get_contents($path));
        self::assertSame(NfoState::Read, $document->state, $path);

        return $document->blocks[0];
    }
}
