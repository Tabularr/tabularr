<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\MediaCopyRow;
use App\Web\Repositories\MediaCopyTitle;
use App\Web\Repositories\MediaTitleCommandsRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * The title commands count a title's folder, and the Copy submenu reads the title and the
 * episodes behind a menu's files and folders.
 */
final class MediaTitleCommandsRepositoryTest extends TestCase
{
    use SeedsMediaTableRows;

    private const string NOW = '2026-10-28 00:00:00';

    private SqliteConnection $db;
    private MediaTitleCommandsRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->repository = new MediaTitleCommandsRepository($main, new SqliteRunnerFactory(), $logger);
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * Every live file under the folder counts, a sidecar too, and not a deleted file or one in
     * a folder whose name merely starts the same. The volumes are the title's seasons there.
     */
    public function testAFolderCountsItsLiveFilesAndTheirVolumes(): void
    {
        $counts = $this->repository->folderCounts(1, '/tv/Example');

        self::assertTrue($counts->isSuccess(), $counts->getMessage());
        self::assertSame(['files' => 4, 'volumes' => 2], $counts->getValue());
        self::assertSame(['files' => 0, 'volumes' => 0], $this->repository->folderCounts(0, '/tv/Example')->getValue());
        self::assertSame(['files' => 0, 'volumes' => 0], $this->repository->folderCounts(1, '')->getValue());
    }

    /** A file holds its episodes in order, a movie file none, and a file with no title is left out. */
    /**
     * A film kept loose in a movie path has its own file as its title path, so that file is the
     * title's one file, and a file whose name merely starts the same is not.
     */
    public function testAFilmKeptLooseCountsItsOwnFile(): void
    {
        $this->seedTitle(3, 'Heat', '/movies/Heat (1995).mkv', ['kind' => 'movie']);
        $this->insert('media_items', ['id' => 301, 'media_title_id' => 3, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        foreach ([[31, 301, '/movies/Heat (1995).mkv'], [32, 20, '/movies/Heat (1995).mkv.part']] as [$id, $item, $path]) {
            $this->insert('media_files', ['id' => $id, 'media_item_id' => $item, 'library_id' => 1, 'file_path' => $path,
                'filename' => basename($path), 'file_extension' => 'mkv', 'file_size' => 1000, 'file_mtime' => 1700000000, 'created_at' => self::NOW]);
        }

        self::assertSame(['files' => 1, 'volumes' => 0], $this->repository->folderCounts(3, '/movies/Heat (1995).mkv')->getValue());
    }

    public function testAFileCarriesItsTitleAndItsEpisodes(): void
    {
        $rows = $this->repository->fileRows([2, 6, 1, 99]);

        self::assertTrue($rows->isSuccess(), $rows->getMessage());
        self::assertEquals([
            new MediaCopyRow('file:2', 1, [
                ['volume' => 1, 'number' => 2, 'name' => 'Two'],
                ['volume' => 1, 'number' => 3, 'name' => 'Three'],
            ]),
            new MediaCopyRow('file:6', 2, []),
            new MediaCopyRow('file:1', 1, [['volume' => 1, 'number' => 1, 'name' => 'Pilot']]),
        ], $rows->getValue());
    }

    /** A title folder and a season inside it belong to the title, and a folder above every title to none. */
    public function testAFolderBelongsToTheNearestTitleFolder(): void
    {
        $rows = $this->repository->folderRows(['/tv/Example/Season 01', '/tv', '/movies/Film (2001)', '/tv/Example Extras']);

        self::assertTrue($rows->isSuccess(), $rows->getMessage());
        self::assertEquals([
            new MediaCopyRow('folder:/tv/Example/Season 01', 1, []),
            new MediaCopyRow('folder:/movies/Film (2001)', 2, []),
        ], $rows->getValue());
    }

    /** A title's site IDs read as text, and one it lacks reads empty. */
    public function testTitlesCarryTheirYearAndIds(): void
    {
        $titles = $this->repository->titles([1, 2]);

        self::assertTrue($titles->isSuccess(), $titles->getMessage());
        self::assertEquals([
            1 => new MediaCopyTitle(1, 'Example', 2020, 'series', '/tv/Example', '371980', '95396', 'tt11280740'),
            2 => new MediaCopyTitle(2, 'Film', 0, 'movie', '/movies/Film (2001)', '', '', ''),
        ], $titles->getValue());
    }

    /** A track carries its MusicBrainz track, and its album the artist, release group and release. */
    public function testATrackAndItsAlbumCarryTheirMusicBrainzIds(): void
    {
        $this->seedTitle(3, 'Destino', '/music/Destino', ['kind' => 'album', 'musicbrainz_artist_id' => 'artist-id',
            'musicbrainz_release_group_id' => 'group-id', 'musicbrainz_release_id' => 'release-id']);
        $this->insert('media_volumes', ['id' => 3, 'media_title_id' => 3, 'number' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $this->insert('media_entries', ['id' => 5, 'media_volume_id' => 3, 'media_title_id' => 3, 'number' => 1, 'name' => 'Alamat',
            'musicbrainz_track_id' => 'track-id', 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $this->insert('media_entry_items', ['media_entry_id' => 5, 'media_item_id' => 30, 'media_title_id' => 3, 'position' => 1, 'created_at' => self::NOW]);
        $this->insert('media_files', ['id' => 8, 'media_item_id' => 30, 'library_id' => 1, 'file_path' => '/music/Destino/01 Alamat.flac',
            'filename' => '01 Alamat.flac', 'file_extension' => 'flac', 'file_size' => 1000, 'file_mtime' => 1700000000, 'created_at' => self::NOW]);

        self::assertEquals(
            [new MediaCopyRow('file:8', 3, [['volume' => 1, 'number' => 1, 'name' => 'Alamat']], ['track-id'])],
            $this->repository->fileRows([8])->getValue(),
        );
        self::assertEquals(
            [3 => new MediaCopyTitle(3, 'Destino', 0, 'album', '/music/Destino', '', '', '', 'artist-id', 'group-id', 'release-id')],
            $this->repository->titles([3])->getValue(),
        );
    }

    /**
     * A series with a double episode, a sidecar beside the pilot, a second season, a deleted
     * file, and a folder whose name starts like the title's. A movie with no year or IDs.
     */
    private function seed(): void
    {
        $this->seedTitle(1, 'Example', '/tv/Example', ['kind' => 'series', 'release_year' => 2020, 'tvdb_id' => 371980, 'tmdb_id' => 95396, 'imdb_id' => 'tt11280740']);
        $this->seedTitle(2, 'Film', '/movies/Film (2001)', ['kind' => 'movie']);
        foreach ([[1, 1], [2, 2]] as [$id, $number]) {
            $this->insert('media_volumes', ['id' => $id, 'media_title_id' => 1, 'number' => $number, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        }
        foreach ([[1, 1, 1, 'Pilot'], [2, 1, 2, 'Two'], [3, 1, 3, 'Three'], [4, 2, 1, 'Return']] as [$id, $volume, $number, $name]) {
            $this->insert('media_entries', ['id' => $id, 'media_volume_id' => $volume, 'media_title_id' => 1, 'number' => $number,
                'name' => $name, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        }
        foreach ([[101, [1]], [102, [2, 3]], [103, [4]]] as [$item, $entries]) {
            $this->insert('media_items', ['id' => $item, 'media_title_id' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
            foreach ($entries as $position => $entry) {
                $this->insert('media_entry_items', ['media_entry_id' => $entry, 'media_item_id' => $item, 'media_title_id' => 1,
                    'position' => $position + 1, 'created_at' => self::NOW]);
            }
        }
        $files = [
            [1, 101, '/tv/Example/Season 01/S01E01.mkv', null],
            [2, 102, '/tv/Example/Season 01/S01E02-E03.mkv', null],
            [3, 101, '/tv/Example/Season 01/S01E01.en.srt', null],
            [4, 103, '/tv/Example/Season 02/S02E01.mkv', null],
            [5, 103, '/tv/Example/Season 02/S02E01.old.mkv', self::NOW],
            [6, 20, '/movies/Film (2001)/Film.mkv', null],
            [7, 101, '/tv/Example Extras/S01E01.mkv', null],
        ];
        foreach ($files as [$id, $item, $path, $deleted]) {
            $this->insert('media_files', ['id' => $id, 'media_item_id' => $item, 'library_id' => 1, 'file_path' => $path,
                'filename' => basename($path), 'file_extension' => pathinfo($path, PATHINFO_EXTENSION), 'file_size' => 1000,
                'file_mtime' => 1700000000, 'created_at' => self::NOW, 'deleted_at' => $deleted]);
        }
        $this->insert('media_files', ['id' => 99, 'media_item_id' => null, 'library_id' => 1, 'file_path' => '/tv/loose.mkv',
            'filename' => 'loose.mkv', 'file_extension' => 'mkv', 'file_size' => 1000, 'file_mtime' => 1700000000, 'created_at' => self::NOW]);
    }
}
