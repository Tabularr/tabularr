<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\FilmFileRoleParser;
use App\Web\Repositories\MediaComparisonFile;
use App\Web\Repositories\MediaComparisonRepository;
use App\Web\Repositories\MediaComparisonTrack;
use App\Web\Repositories\MediaFolderFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * The comparison reads a title's media files with their episodes, tracks and release group, in
 * volume and entry order, and leaves out sidecars, deleted files and other libraries' copies.
 */
final class MediaComparisonRepositoryTest extends TestCase
{
    use SeedsMediaTableRows;

    private const string NOW = '2026-10-28 00:00:00';

    private SqliteConnection $db;
    private MediaComparisonRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->repository = new MediaComparisonRepository($main, new SqliteRunnerFactory(), $logger, new FilmFileRoleParser());
        $this->seedSeries();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** One library's media files, the season 1 episodes before season 2, with no sidecar and no deleted file. */
    public function testItListsOneLibrarysMediaFilesInEpisodeOrder(): void
    {
        $files = $this->files(1, 1);

        self::assertSame([1, 2, 3], array_map(static fn(MediaComparisonFile $file): int => $file->id, $files));
        self::assertSame([1, 1, 2], array_map(static fn(MediaComparisonFile $file): ?int => $file->volume, $files));
        self::assertSame([['number' => 1, 'name' => 'Pilot', 'volume' => 1]], $files[0]->entries);
        self::assertSame('2020-01-01', $files[0]->aired);
        self::assertSame(1800.0, $files[0]->duration);
        self::assertSame(3000000, $files[0]->bitrate);
    }

    /** Without a library, another library's copy of an episode is a row too. */
    public function testEveryLibraryIsReadWhenNoneIsGiven(): void
    {
        self::assertSame([1, 5, 2, 3], array_map(static fn(MediaComparisonFile $file): int => $file->id, $this->files(1, 0)));
    }

    /** A folder keeps to the files under it, and not to a folder whose name merely starts the same. */
    public function testAFolderKeepsToTheFilesUnderIt(): void
    {
        $files = $this->files(1, 0, '/tv/Example/Season 01');

        self::assertSame([1, 2], array_map(static fn(MediaComparisonFile $file): int => $file->id, $files));
    }

    /**
     * A folder's Files read every live file of the title under it in path order, its artwork
     * too, in one library or all of them.
     */
    public function testAFoldersFilesAreEveryTypeUnderIt(): void
    {
        $files = $this->repository->listFolderFiles(1, 1, '/tv/Example/Season 01');

        self::assertTrue($files->isSuccess(), $files->getMessage());
        self::assertSame(['S01E01.jpg', 'S01E01.mkv', 'S01E02.mkv'], array_map(static fn(MediaFolderFile $file): string => $file->filename, $files->getValue()));
        self::assertSame('jpg', $files->getValue()[0]->extension);
        self::assertSame(1004, $files->getValue()[0]->size);
        self::assertSame(self::NOW, $files->getValue()[0]->added);
        self::assertCount(4, $this->repository->listFolderFiles(1, 0, '/tv/Example')->getValue());
        self::assertTrue($this->repository->listFolderFiles(0, 0, '/tv/Example')->isFailure());
    }

    /**
     * A film kept loose in a movie path has its own file as its title path, so asking for that
     * path lists the film itself, in the title's files and in its Files pane.
     */
    public function testAFilmKeptLooseIsTheFileItsTitlePathNames(): void
    {
        $this->seedTitle(3, 'Heat', '/movies/Heat (1995).mkv', ['kind' => 'movie']);
        $this->insert('media_items', ['id' => 301, 'media_title_id' => 3, 'kind' => 'media', 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $this->insert('media_files', ['id' => 31, 'media_item_id' => 301, 'library_id' => 1, 'file_path' => '/movies/Heat (1995).mkv', 'filename' => 'Heat (1995).mkv',
            'file_extension' => 'mkv', 'file_size' => 1, 'file_mtime' => 1700000000, 'created_at' => self::NOW]);

        self::assertSame([31], array_map(static fn(MediaComparisonFile $file): int => $file->id, $this->files(3, 0, '/movies/Heat (1995).mkv')));
        $folderFiles = $this->repository->listFolderFiles(3, 0, '/movies/Heat (1995).mkv');
        self::assertTrue($folderFiles->isSuccess(), $folderFiles->getMessage());
        self::assertSame(['Heat (1995).mkv'], array_map(static fn(MediaFolderFile $file): string => $file->filename, $folderFiles->getValue()));
    }

    /** Each file's tracks come video first, then audio, then subtitles, with their labels and flags. */
    public function testTracksCarryTheirKindLanguageFormatAndFlags(): void
    {
        $tracks = $this->files(1, 1)[0]->tracks;

        self::assertSame(
            [
                [MediaComparisonTrack::VIDEO, '', 'HEVC 1080p', false],
                [MediaComparisonTrack::AUDIO, 'EN', 'AAC 2.0', false],
                [MediaComparisonTrack::AUDIO, 'JA', 'FLAC 2.0', true],
                [MediaComparisonTrack::SUBTITLE, 'EN', 'SRT', false],
            ],
            array_map(static fn(MediaComparisonTrack $track): array => [$track->kind, $track->language, $track->format, $track->default], $tracks),
        );
        self::assertSame('SDH', $tracks[3]->title);
    }

    /** The app's own release group wins over the media manager's, which fills in where the app has none. */
    public function testTheAppsReleaseGroupWinsOverTheMediaManagers(): void
    {
        $files = $this->files(1, 1);

        self::assertSame(['NTb', 'FLUX', ''], array_map(static fn(MediaComparisonFile $file): string => $file->releaseGroup, $files));
    }

    /** The quality, the streaming service in capitals and the edition come from the app's release facts. */
    public function testReleaseFactsComeFromTheAppsRelease(): void
    {
        $files = $this->files(1, 1);

        self::assertSame(['WEBDL-1080p', 'Prime Video', 'Extended'], [$files[0]->quality, $files[0]->service, $files[0]->edition]);
        self::assertSame(['', '', ''], [$files[1]->quality, $files[1]->service, $files[1]->edition]);
    }

    /** A film's extra names its type from its path, whether a folder or a suffix gives it, and the film names none. */
    public function testAFilmsExtrasNameTheirTypeAndTheFilmNamesNone(): void
    {
        $this->seedTitle(2, 'Metropolis', '/movies/Metropolis (1927)', ['kind' => 'movie']);
        $this->insert('media_items', ['id' => 201, 'media_title_id' => 2, 'kind' => 'media', 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        foreach ([[202, 'trailers/teaser'], [203, 'metropolis (1927)-featurette']] as [$item, $key]) {
            $this->insert('media_title_extras', ['id' => $item, 'media_title_id' => 2, 'extra_key' => $key, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
            $this->insert('media_items', ['id' => $item, 'media_title_id' => 2, 'kind' => 'extra', 'extra_key' => $key, 'media_title_extra_id' => $item, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        }
        foreach ([[21, 201, 'Metropolis (1927).mkv'], [22, 202, 'Trailers/Teaser.mkv'], [23, 203, 'Metropolis (1927)-featurette.mkv']] as [$id, $item, $below]) {
            $path = '/movies/Metropolis (1927)/' . $below;
            $this->insert('media_files', ['id' => $id, 'media_item_id' => $item, 'library_id' => 1, 'file_path' => $path, 'filename' => basename($path),
                'file_extension' => 'mkv', 'file_size' => 1, 'file_mtime' => 1700000000, 'created_at' => self::NOW]);
        }

        $extras = [];
        foreach ($this->files(2, 1) as $file) {
            $extras[$file->id] = $file->extra;
        }
        ksort($extras);

        self::assertSame([21 => '', 22 => 'Trailer', 23 => 'Featurette'], $extras);
        self::assertSame('Trailer', $this->repository->listFiles([22])->getValue()[0]->extra);
    }

    public function testAnInvalidTitleFailsAndAnEmptyTitleListsNothing(): void
    {
        self::assertTrue($this->repository->listTitleFiles(0)->isFailure());
        $empty = $this->repository->listTitleFiles(99);
        self::assertTrue($empty->isSuccess());
        self::assertSame([], $empty->getValue());
    }

    /**
     * A selection's files come by id in table order, with their title, whatever kind of file
     * they are, and without a deleted one or an id twice.
     */
    public function testASelectionsFilesComeByIdInPathOrderWithTheirTitle(): void
    {
        $result = $this->repository->listFiles([3, 4, 1, 6, 1]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $files = $result->getValue();
        self::assertSame([4, 1, 3], array_map(static fn(MediaComparisonFile $file): int => $file->id, $files));
        self::assertSame(['Example', 'Example', 'Example'], array_map(static fn(MediaComparisonFile $file): string => $file->titleName, $files));
        self::assertSame('series', $files[1]->titleKind);
        self::assertSame([['number' => 1, 'name' => 'Pilot', 'volume' => 1]], $files[1]->entries);
        self::assertSame('NTb', $files[1]->releaseGroup);
        self::assertSame([], $this->repository->listFiles([])->getValue());
    }

    /** A season's own name and summary come from a media server that has a summary for it. */
    public function testAVolumeHasTheTextAMediaServerGivesIt(): void
    {
        $this->insert('connections', ['id' => 2, 'config_key' => 'plex-1', 'name' => 'Plex', 'type' => 'plex']);
        $this->insert('mediaserver_volumes', ['media_volume_id' => 1, 'connection_id' => 2, 'service' => 'plex', 'remote_id' => '55',
            'title' => 'Season 1', 'summary' => 'Where it begins.', 'created_at' => self::NOW, 'updated_at' => self::NOW]);

        $text = $this->repository->volumeText(1, 1);
        self::assertTrue($text->isSuccess());
        self::assertSame(['name' => 'Season 1', 'summary' => 'Where it begins.'], $text->getValue());
        self::assertSame(['name' => '', 'summary' => ''], $this->repository->volumeText(1, 2)->getValue());
    }

    /** The summary the merge picked wins over the first media server's, with the merged name. */
    public function testAVolumesMergedTextWins(): void
    {
        $this->insert('connections', ['id' => 2, 'config_key' => 'plex-1', 'name' => 'Plex', 'type' => 'plex']);
        $this->insert('mediaserver_volumes', ['media_volume_id' => 1, 'connection_id' => 2, 'service' => 'plex', 'remote_id' => '55',
            'title' => 'Season 1', 'summary' => 'Where it begins.', 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $this->insert('shared_strings', ['id' => 900, 'kind' => 2, 'hash' => 1, 'value' => 'The merged story.']);
        $this->db->exec("UPDATE media_volumes SET name = 'Book One', summary_id = 900 WHERE id = 1");

        self::assertSame(['name' => 'Book One', 'summary' => 'The merged story.'], $this->repository->volumeText(1, 1)->getValue());
    }

    /** @return list<MediaComparisonFile> */
    /**
     * The songs of a disc of another release than the album's own name that release, by the album tag
     * of its songs, else by its MusicBrainz release ID, and the album's own songs name none.
     */
    public function testTheSongsOfAnotherReleaseNameIt(): void
    {
        $this->seedTitle(2, 'Surface', '/music/Kelp/Surface', ['kind' => 'album']);
        $deluxe = 'bbbbbbbb-0000-4000-8000-000000000002';
        $demos = 'cccccccc-0000-4000-8000-000000000003';
        foreach ([[10, ''], [11, $deluxe], [12, $demos]] as [$volume, $edition]) {
            $this->insert('media_volumes', ['id' => $volume, 'media_title_id' => 2, 'number' => 1, 'edition' => $edition, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        }
        $songs = [
            [20, 10, 1, '01 - Tide.flac', 'Surface', 'aaaaaaaa-0000-4000-8000-000000000001'],
            [21, 10, 2, '02 - Reef.flac', 'Surface', 'aaaaaaaa-0000-4000-8000-000000000001'],
            [22, 11, 1, 'Deluxe/01 - Tide.flac', null, $deluxe],
            [23, 11, 2, 'Deluxe/02 - Reef.flac', 'Surface <Deluxe> & "More"', $deluxe],
            [24, 12, 1, 'Demos/01 - Tide.flac', '', $demos],
        ];
        foreach ($songs as [$id, $volume, $number, $name, $album, $release]) {
            $this->insert('media_entries', ['id' => $id, 'media_volume_id' => $volume, 'media_title_id' => 2, 'number' => $number, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
            $this->insert('media_items', ['id' => 200 + $id, 'media_title_id' => 2, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
            $this->insert('media_entry_items', ['media_entry_id' => $id, 'media_item_id' => 200 + $id, 'media_title_id' => 2, 'created_at' => self::NOW]);
            $this->insert('media_files', ['id' => $id, 'media_item_id' => 200 + $id, 'library_id' => 1, 'file_path' => '/music/Kelp/Surface/' . $name,
                'filename' => basename($name), 'file_extension' => 'flac', 'file_size' => 1, 'file_mtime' => 1700000000, 'created_at' => self::NOW]);
            $this->insert('mediainfo_music_tags', ['media_file_id' => $id, 'album' => $album, 'musicbrainz_release_id' => $release]);
        }

        $files = $this->files(2, 1);

        self::assertSame([20, 21, 22, 23, 24], array_map(static fn(MediaComparisonFile $file): int => $file->id, $files));
        self::assertSame(['', '', $deluxe, $deluxe, $demos], array_map(static fn(MediaComparisonFile $file): string => $file->releaseEdition, $files));
        self::assertSame(
            ['', '', 'Surface <Deluxe> & "More"', 'Surface <Deluxe> & "More"', $demos],
            array_map(static fn(MediaComparisonFile $file): string => $file->release, $files),
        );
    }

    /** @return list<MediaComparisonFile> */
    private function files(int $titleId, int $libraryId, string $folder = ''): array
    {
        $result = $this->repository->listTitleFiles($titleId, $libraryId, $folder);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * Two seasons of three episodes in library 1, a cover beside the pilot, a deleted copy of
     * episode 2, the pilot again in library 2, and a folder whose name starts like Season 01's.
     */
    private function seedSeries(): void
    {
        $this->insert('libraries', ['id' => 1, 'name' => 'TV']);
        $this->insert('libraries', ['id' => 2, 'name' => 'TV 4K']);
        $this->insert('connections', ['id' => 1, 'config_key' => 'sonarr-1', 'name' => 'Sonarr', 'type' => 'sonarr']);
        $this->seedTitle(1, 'Example', '/tv/Example', ['kind' => 'series']);
        foreach ([[1, 1], [2, 2]] as [$id, $number]) {
            $this->insert('media_volumes', ['id' => $id, 'media_title_id' => 1, 'number' => $number, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        }
        foreach ([[1, 1, 1, 'Pilot', '2020-01-01'], [2, 1, 2, 'Two', '2020-01-08'], [3, 2, 1, 'Return', '2021-01-01']] as [$id, $volume, $number, $name, $aired]) {
            $this->insert('media_entries', ['id' => $id, 'media_volume_id' => $volume, 'media_title_id' => 1, 'number' => $number,
                'name' => $name, 'release_date' => $aired, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        }
        foreach ([[101, 1], [102, 2], [103, 3], [104, 1], [106, 1]] as [$item, $entry]) {
            $this->insert('media_items', ['id' => $item, 'media_title_id' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
            $this->insert('media_entry_items', ['media_entry_id' => $entry, 'media_item_id' => $item, 'media_title_id' => 1, 'created_at' => self::NOW]);
        }
        $files = [
            [1, 101, 1, '/tv/Example/Season 01/S01E01.mkv', null],
            [2, 102, 1, '/tv/Example/Season 01/S01E02.mkv', null],
            [3, 103, 1, '/tv/Example/Season 02/S02E01.mkv', null],
            [4, 101, 1, '/tv/Example/Season 01/S01E01.jpg', null],
            [5, 104, 2, '/tv4k/Example/Season 01/S01E01.mkv', null],
            [6, 102, 1, '/tv/Example/Season 01/S01E02.old.mkv', self::NOW],
            [7, 106, 1, '/tv/Example/Season 01 Extras/S01E01.mkv', self::NOW],
        ];
        foreach ($files as [$id, $item, $library, $path, $deleted]) {
            $this->insert('media_files', ['id' => $id, 'media_item_id' => $item, 'library_id' => $library, 'file_path' => $path,
                'filename' => basename($path), 'file_extension' => pathinfo($path, PATHINFO_EXTENSION), 'file_size' => 1000 + $id,
                'file_mtime' => 1700000000, 'created_at' => self::NOW, 'deleted_at' => $deleted]);
        }
        $this->insert('mediainfo_general_tracks', ['media_file_id' => 1, 'source_mtime' => 1, 'source_size' => 1, 'duration' => 1800.0, 'overall_bit_rate' => 3000000]);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 1, 'stream_order' => 0, 'format' => 'HEVC', 'width' => 1920, 'height' => 1080]);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 1, 'stream_order' => 1, 'format' => 'AAC', 'channels' => 2, 'language_normalized' => 'EN', 'default' => 0]);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 1, 'stream_order' => 2, 'format' => 'FLAC', 'channels' => 2, 'language_normalized' => 'JA', 'default' => 1]);
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 1, 'stream_order' => 3, 'format' => 'UTF-8', 'codec_id' => 'S_TEXT/UTF8', 'language_normalized' => 'EN', 'title' => 'SDH']);
        $this->insert('media_file_releases', ['media_file_id' => 1, 'release_group' => 'NTb', 'quality_name' => 'WEBDL-1080p', 'streaming_service' => 'amzn',
            'edition' => 'Extended', 'parsed_from' => 'S01E01-NTb.mkv', 'parser_version' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        foreach ([[1, 'IGNORED'], [2, 'FLUX']] as [$fileId, $group]) {
            $this->insert('mediamanager_files', ['media_file_id' => $fileId, 'connection_id' => 1, 'service' => 'sonarr', 'remote_file_id' => (string) $fileId,
                'release_group' => $group, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        }
    }
}
