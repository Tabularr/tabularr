<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\TrackPresetSampleFileRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A sample file is live, in a container Edit Tracks edits and has MediaInfo, and of several the
 * first by path wins.
 *
 * Title 1 has items 1 and 2. Item 1 holds S01E02.mkv; item 2 holds S01E01.mkv, which has no
 * MediaInfo, and S01E01.srt. Item 3 of title 2 holds a deleted file. Entry 5 is item 1.
 */
final class TrackPresetSampleFileRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private TrackPresetSampleFileRepository $repository;

    protected function setUp(): void
    {
        $tempDir = $this->createTemporaryDirectory('tpb-sample');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($tempDir);
        $mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $mainDatabase->getDb();
        $this->db->exec("CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER, kind TEXT NOT NULL DEFAULT 'title')");
        $this->db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER, media_item_id INTEGER, PRIMARY KEY (media_entry_id, media_item_id))');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, file_path TEXT, file_extension TEXT, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE mediainfo_general_tracks (media_file_id INTEGER)');
        $this->db->exec('INSERT INTO media_items (id, media_title_id) VALUES (1, 1), (2, 1), (3, 2)');
        $this->db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id) VALUES (5, 1)');
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, file_extension, deleted_at) VALUES
            (10, 1, '/m/Show/S01E02.mkv', 'mkv', NULL),
            (11, 2, '/m/Show/S01E01.mkv', 'mkv', NULL),
            (12, 2, '/m/Show/S01E01.srt', 'srt', NULL),
            (13, 3, '/m/Movie/Movie.mp4', 'mp4', '2026-01-01 00:00:00')");
        $this->db->exec('INSERT INTO mediainfo_general_tracks (media_file_id) VALUES (10), (12), (13)');
        $this->repository = new TrackPresetSampleFileRepository($mainDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testATitleStandsForItsFirstQualifyingFile(): void
    {
        self::assertSame(['id' => 10, 'path' => '/m/Show/S01E02.mkv'], $this->repository->firstFileOfTitle(1));
    }

    /** A film's feature stands for it although its trailer sorts first by path. */
    public function testAFilmsFeatureComesBeforeItsExtras(): void
    {
        $this->db->exec("INSERT INTO media_items (id, media_title_id, kind) VALUES (7, 3, 'extra'), (8, 3, 'media')");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, file_extension, deleted_at) VALUES
            (20, 7, '/m/Film/Film (2000)-behindthescenes.mkv', 'mkv', NULL),
            (21, 8, '/m/Film/Film (2000).mkv', 'mkv', NULL)");
        $this->db->exec('INSERT INTO mediainfo_general_tracks (media_file_id) VALUES (20), (21)');

        self::assertSame(['id' => 21, 'path' => '/m/Film/Film (2000).mkv'], $this->repository->firstFileOfTitle(3));
    }

    public function testATitleWhoseFilesAreGoneHasNone(): void
    {
        self::assertNull($this->repository->firstFileOfTitle(2));
    }

    public function testAnEntryStandsForItsFile(): void
    {
        self::assertSame(['id' => 10, 'path' => '/m/Show/S01E02.mkv'], $this->repository->firstFileOfEntry(5));
        self::assertNull($this->repository->firstFileOfEntry(6));
    }

    public function testAPathQualifiesOnlyForALiveEditableFileWithMediaInfo(): void
    {
        self::assertSame(['id' => 10, 'path' => '/m/Show/S01E02.mkv'], $this->repository->fileAtPath('/m/Show/S01E02.mkv'));
        self::assertNull($this->repository->fileAtPath('/m/Show/S01E01.mkv'), 'No MediaInfo.');
        self::assertNull($this->repository->fileAtPath('/m/Show/S01E01.srt'), 'Not a container Edit Tracks edits.');
        self::assertNull($this->repository->fileAtPath('/m/Movie/Movie.mp4'), 'Deleted.');
    }
}
