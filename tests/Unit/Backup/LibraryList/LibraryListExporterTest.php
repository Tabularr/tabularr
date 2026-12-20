<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\LibraryList;

use App\Backup\LibraryList\LibraryListArchive;
use App\Backup\LibraryList\LibraryListExport;
use App\Backup\LibraryList\LibraryListExporter;
use App\Backup\LibraryList\LibraryListFolder;
use App\Backup\LibraryList\LibraryListRequest;
use App\Backup\LibraryList\LibraryListTitleFacts;
use App\Backup\LibraryList\LibraryListTrigger;
use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\History\LibraryHistoryRepository;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Writes real library lists from a small library into a temporary folder and reads them back:
 * the two CSVs, the three import lists, the manifest, the folder's name and the pruning.
 */
final class LibraryListExporterTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string EARLY = '2026-08-13 00:00:00';

    private SqliteConnection $db;
    private MainDatabase $main;
    private string $dir;
    private int $retention = 14;

    /** @var list<string> */
    private array $libraryRoots = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->main = $main;
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();

        $this->dir = str_replace('\\', '/', $this->createTemporaryDirectory('library-list-exporter'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTodayListsOnlyTheFilesStillHere(): void
    {
        $this->seedLibrary();

        $export = self::assertSucceeded($this->exporter()->export($this->today()));

        self::assertSame('2026-11-15', $export->forDate);
        self::assertSame(4, $export->files);
        self::assertSame(['tabularr-titles-2026-11-15.csv', 'tabularr-files-2026-11-15.csv.gz'], array_slice($export->fileNames, 0, 2));
    }

    public function testAnEmptyLibraryWritesNothingAndSaysWhy(): void
    {
        $result = $this->exporter()->export($this->today());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('No library has been scanned yet', $result->getMessage());
        self::assertSame([], self::entries($this->dir));
    }

    public function testEveryFileListWritesTheTwoCsvsTheImportListsAndAManifest(): void
    {
        $this->seedLibrary();

        $request = self::assertSucceeded(LibraryListRequest::forDay('2026-09-15', new \DateTimeZone('UTC'), $this->now(), false, LibraryListTrigger::Manual));
        $export = self::assertSucceeded($this->exporter()->export($request));

        self::assertMatchesRegularExpression('/^library-list-\d{8}-\d{6}$/', $export->folderName);
        self::assertSame($this->dir . '/' . $export->folderName, $export->path);
        self::assertSame([$export->folderName], self::entries($this->dir), 'The staging folder is gone.');
        self::assertSame(4, $export->titles);
        self::assertSame(5, $export->files);
        self::assertSame(LibraryListTrigger::Manual, $export->trigger);
        self::assertSame(['tabularr-titles-2026-09-15.csv', 'tabularr-files-2026-09-15.csv.gz', 'radarr-list.json', 'sonarr-list.json', 'lidarr-list.json'], $export->fileNames);
        self::assertSame([...$export->fileNames, LibraryListExport::MANIFEST], array_values(array_intersect([...$export->fileNames, LibraryListExport::MANIFEST], self::entries($export->path))));

        $titles = $this->readCsv($export->path . '/tabularr-titles-2026-09-15.csv');
        self::assertSame(
            ['Status', 'Kind', 'Title', 'Year', 'TMDB', 'TheTVDB', 'IMDb', 'MusicBrainz Artist', 'MusicBrainz Release Group', 'Library', 'Root Folder', 'Title Folder', 'Quality Profile', 'Monitored', 'Files Then', 'Files Now', 'Size Then', 'Removed', 'Why'],
            $titles[0],
        );
        $byTitle = [];
        foreach (array_slice($titles, 1) as $row) {
            $byTitle[$row[2]] = $row;
        }
        self::assertSame(['Current', 'Movie', 'Arrival', '2020', '329865', '', 'tt2543164', '', '', 'Movies', '/movies', 'Arrival (2016)', 'HD-1080p', 'Yes', '1', '1', '1000', '', ''], $byTitle['Arrival']);
        self::assertSame('Partly Removed', $byTitle['Severance'][0]);
        self::assertSame('Series', $byTitle['Severance'][1]);
        self::assertSame('Trashed', $byTitle['Severance'][18]);
        self::assertSame("'=Formula", $byTitle["'=Formula"][2], 'A title a spreadsheet would run is guarded.');
        self::assertSame('Album', $byTitle['Abbey Road'][1]);

        $files = $this->readCsv('compress.zlib://' . $export->path . '/tabularr-files-2026-09-15.csv.gz');
        self::assertCount(6, $files);
        self::assertSame(['Status', 'Kind', 'Title', 'Year', 'TMDB', 'TheTVDB', 'IMDb', 'MusicBrainz Artist', 'MusicBrainz Release Group', 'Season', 'Episode', 'Disc', 'Track', 'Path', 'Size', 'Added', 'Indexed', 'Removed', 'Why'], $files[0]);
        $byPath = [];
        foreach (array_slice($files, 1) as $row) {
            $byPath[$row[13]] = $row;
        }
        $episode = $byPath['/shows/Severance/S01E02.mkv'];
        self::assertSame(['Removed', 'Series', 'Severance', '2020', '95396', '371980', '', '', '', '1', '2'], array_slice($episode, 0, 11));
        self::assertSame('2026-10-02 08:00:00 +00:00', $episode[17]);
        self::assertSame('Trashed', $episode[18]);
        self::assertSame('Current', $byPath['/movies/Arrival (2016)/Arrival.mkv'][0] ?? null, 'A file still in the library is Current, as List Library File History calls it.');
        $track = $byPath['/music/Abbey Road/01.flac'];
        self::assertSame(['', '', '1', '1'], array_slice($track, 9, 4), 'A track is a disc and a track, not a season and an episode.');

        self::assertSame([['id' => 329865]], $this->readJson($export->path . '/radarr-list.json'));
        self::assertSame([['title' => 'Severance', 'tvdbId' => 371980, 'tmdbId' => 95396]], $this->readJson($export->path . '/sonarr-list.json'));
        self::assertSame([['MusicBrainzId' => 'b10bbbfc-cf9e-42e0-be17-e2c3e1d2600d']], $this->readJson($export->path . '/lidarr-list.json'));
    }

    /**
     * A file of several episodes lists each of them, and a removed one says which of its episodes is
     * still missing where other files hold the rest.
     */
    public function testAFileOfSeveralEpisodesListsThemAndTheOnesStillMissing(): void
    {
        $shows = $this->library('Shows');
        $title = $this->title('Dark', '/shows/Dark', 'series', ['tvdb_id' => 334824]);
        $entries = [];
        foreach ([1, 3, 4, 5] as $number) {
            $item = $this->item($title, $number);
            $entries[$number] = [RowCast::int($this->db->querySingle("SELECT media_entry_id FROM media_entry_items WHERE media_item_id = $item")), $item];
        }
        $this->db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ($title, 2, '2026-08-13', '2026-08-13')");
        $second = $this->db->lastInsertRowID();
        $this->db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ($second, $title, 1, '2026-08-13', '2026-08-13')");
        $entries['S02E01'] = [$this->db->lastInsertRowID(), 0];
        $holds = function (int ...$ids) use ($title): int {
            $this->db->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ($title, 'media', '2026-08-13', '2026-08-13')");
            $item = $this->db->lastInsertRowID();
            foreach ($ids as $index => $id) {
                $this->db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ($id, $item, $title, $index + 1, '2026-08-13')");
            }

            return $item;
        };
        $this->file($holds($entries[3][0], $entries[4][0]), $shows, '/shows/Dark/follow.mkv', 1, null, null);
        $this->file($holds($entries[3][0], $entries[5][0]), $shows, '/shows/Dark/apart.mkv', 1, null, null);
        $this->file($holds($entries[5][0], $entries['S02E01'][0]), $shows, '/shows/Dark/seasons.mkv', 1, null, null);
        $this->file($holds($entries[1][0], $entries[3][0]), $shows, '/shows/Dark/left.mkv', 1, '2026-10-02 08:00:00', 'missing');

        $export = self::assertSucceeded($this->exporter()->export(self::assertSucceeded(LibraryListRequest::forDay('2026-09-15', new \DateTimeZone('UTC'), $this->now(), false, LibraryListTrigger::Manual))));

        $rows = [];
        foreach (array_slice($this->readCsv('compress.zlib://' . $export->path . '/tabularr-files-2026-09-15.csv.gz'), 1) as $row) {
            $rows[basename($row[13])] = [$row[0], $row[9], $row[10], $row[18]];
        }
        ksort($rows);
        self::assertSame([
            'apart.mkv' => ['Current', '1', '3, 5', ''],
            'follow.mkv' => ['Current', '1', '3-4', ''],
            'left.mkv' => ['Removed', '1', '1, 3', 'Gone from disk. Still missing: S01E01'],
            'seasons.mkv' => ['Current', '1, 2', 'S01E05, S02E01', ''],
        ], $rows);
    }

    public function testRemovedFilesOnlyListsWhatHasLeft(): void
    {
        $this->seedLibrary();
        $zone = new \DateTimeZone('UTC');
        $request = self::assertSucceeded(LibraryListRequest::forDay('2026-09-15', $zone, $this->now(), true, LibraryListTrigger::Manual));

        $export = self::assertSucceeded($this->exporter()->export($request));

        self::assertTrue($export->removedOnly);
        self::assertSame(1, $export->files);
        $files = $this->readCsv('compress.zlib://' . $export->path . '/tabularr-files-2026-09-15.csv.gz');
        self::assertSame('/shows/Severance/S01E02.mkv', $files[1][13]);
    }

    public function testAFolderInsideALibraryIsRefused(): void
    {
        $this->seedLibrary();
        $this->libraryRoots = [$this->dir];

        $result = $this->exporter()->export($this->today());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('inside a library', $result->getMessage());
        self::assertSame([], self::entries($this->dir));
    }

    public function testAMissingFolderIsRefusedAndNotMade(): void
    {
        $this->seedLibrary();
        $configured = $this->dir . '/not-here';

        $result = $this->exporter($configured)->export($this->today());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('does not exist', $result->getMessage());
        self::assertDirectoryDoesNotExist($configured);
    }

    public function testAStagingFolderAKilledRunLeftIsCleared(): void
    {
        $this->seedLibrary();
        mkdir($this->dir . '/.library-list-partial-deadbeef');
        file_put_contents($this->dir . '/.library-list-partial-deadbeef/tabularr-titles-2026-11-15.csv', 'half');

        $export = self::assertSucceeded($this->exporter()->export($this->today()));

        self::assertSame([$export->folderName], self::entries($this->dir));
    }

    public function testAnExportStartedWhileAnotherWritesLeavesItsStagingFolderAndBothFinish(): void
    {
        $this->seedLibrary();
        $second = null;
        $progress = function (int $percent, string $message) use (&$second): void {
            if ($percent === 10 && $second === null) {
                $second = $this->exporter()->export($this->today());
            }
        };

        $first = self::assertSucceeded($this->exporter()->export($this->today(), $progress));

        self::assertNotNull($second);
        $other = self::assertSucceeded($second);
        self::assertNotSame($first->folderName, $other->folderName);
        self::assertSame(4, $first->files);
        self::assertSame(4, $other->files);
        $expected = [$first->folderName, $other->folderName];
        sort($expected);
        self::assertSame($expected, self::entries($this->dir), 'Only the two exports remain, with no lock or staging folder.');
    }

    public function testALockLeftByARunKilledBeforeItMadeItsFolderIsCleared(): void
    {
        $this->seedLibrary();
        file_put_contents($this->dir . '/.library-list-partial-deadbeef.lock', '');

        $export = self::assertSucceeded($this->exporter()->export($this->today()));

        self::assertSame([$export->folderName], self::entries($this->dir));
    }

    public function testOlderListsBeyondTheRetentionCountArePrunedAndAForeignFolderIsKept(): void
    {
        $this->seedLibrary();
        $this->retention = 2;
        foreach (['library-list-20260101-000000', 'library-list-20260102-000000'] as $old) {
            mkdir($this->dir . '/' . $old);
            file_put_contents($this->dir . '/' . $old . '/a.csv', 'x');
            file_put_contents($this->dir . '/' . $old . '/' . LibraryListExport::MANIFEST, (string) json_encode([
                'format' => 1, 'written_at' => '2026-01-01T00:00:00+00:00', 'for_date' => '2026-01-01', 'files_listed' => 'every',
                'trigger' => 'manual', 'titles' => 1, 'files' => 1, 'size_bytes' => 1, 'file_names' => ['a.csv'],
            ]));
        }
        mkdir($this->dir . '/my-notes');

        $export = self::assertSucceeded($this->exporter()->export($this->today()));

        self::assertSame(['library-list-20260102-000000', $export->folderName, 'my-notes'], self::entries($this->dir));
        $archive = $this->archive($this->dir);
        self::assertSame([$export->folderName, 'library-list-20260102-000000'], array_map(static fn(LibraryListExport $e): string => $e->folderName, $archive->exports()));
    }

    public function testADownloadServesOnlyAFileTheManifestNames(): void
    {
        $this->seedLibrary();
        $export = self::assertSucceeded($this->exporter()->export($this->today()));
        $archive = $this->archive($this->dir);

        self::assertSame($export->path . '/radarr-list.json', $archive->downloadPath($export->folderName, 'radarr-list.json'));
        self::assertNull($archive->downloadPath($export->folderName, LibraryListExport::MANIFEST));
        self::assertNull($archive->downloadPath($export->folderName, '../' . $export->folderName . '/radarr-list.json'));
        self::assertNull($archive->downloadPath('..', 'radarr-list.json'));
        self::assertNull($archive->downloadPath('library-list-20990101-000000', 'radarr-list.json'));
    }

    public function testTwoListsInTheSameSecondGetTheirOwnFolders(): void
    {
        $this->seedLibrary();
        $exporter = $this->exporter();

        $first = self::assertSucceeded($exporter->export($this->today()));
        $second = self::assertSucceeded($exporter->export($this->today()));

        self::assertNotSame($first->folderName, $second->folderName);
        self::assertCount(2, self::entries($this->dir));
    }

    /**
     * Arrival is a movie that stays. Severance is a series that lost one episode to the trash
     * after the 15th of September. The music title is an album, and the formula title tests the
     * guard.
     */
    private function seedLibrary(): void
    {
        $movies = $this->library('Movies');
        $shows = $this->library('Shows');
        $music = $this->library('Music');
        $this->db->exec("INSERT INTO connections (config_key, name, type) VALUES ('radarr_1', 'Radarr', 'radarr')");
        $connection = $this->db->lastInsertRowID();

        $arrival = $this->title('Arrival', '/movies/Arrival (2016)', 'movie', ['tmdb_id' => 329865, 'imdb_id' => 'tt2543164']);
        $this->db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, monitored, quality_profile, created_at, updated_at)
            VALUES ($arrival, $connection, 'radarr', 1, 'HD-1080p', '2026-08-13', '2026-08-13')");
        $this->file($this->item($arrival, null), $movies, '/movies/Arrival (2016)/Arrival.mkv', 1000, null, null);

        $severance = $this->title('Severance', '/shows/Severance', 'series', ['tvdb_id' => 371980, 'tmdb_id' => 95396]);
        $this->file($this->item($severance, 1), $shows, '/shows/Severance/S01E01.mkv', 2000, null, null);
        $this->file($this->item($severance, 2), $shows, '/shows/Severance/S01E02.mkv', 2500, '2026-10-02 08:00:00', 'trashed');
        $this->title('=Formula', '/movies/=Formula', 'movie', []);
        $this->file($this->item($this->db->lastInsertRowID(), null), $movies, '/movies/=Formula/f.mkv', 10, null, null);

        $album = $this->title('Abbey Road', '/music/Abbey Road', 'album', ['musicbrainz_artist_id' => 'B10BBBFC-CF9E-42E0-BE17-E2C3E1D2600D']);
        $this->file($this->item($album, 1), $music, '/music/Abbey Road/01.flac', 300, null, null);
    }

    private function library(string $name): int
    {
        $this->db->exec("INSERT INTO libraries (name, kind) VALUES ('$name', 'library')");
        return $this->db->lastInsertRowID();
    }

    /** @param array<string, int|string> $ids */
    private function title(string $name, string $path, string $kind, array $ids): int
    {
        $columns = ['title', 'title_path', 'release_year', 'kind', 'created_at', 'updated_at', ...array_keys($ids)];
        $stmt = $this->db->prepare('INSERT INTO media_titles (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')');
        self::assertNotFalse($stmt);
        foreach (['title' => $name, 'title_path' => $path, 'release_year' => 2020, 'kind' => $kind, 'created_at' => self::EARLY, 'updated_at' => self::EARLY] + $ids as $column => $value) {
            $stmt->bindValue(':' . $column, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        self::assertNotFalse($stmt->execute());
        return $this->db->lastInsertRowID();
    }

    /** An item of the title, linked to entry `$number` of volume 1, or an entry-less item. */
    private function item(int $titleId, ?int $number): int
    {
        $kind = 'media';
        $this->db->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ($titleId, '$kind', '2026-08-13', '2026-08-13')");
        $itemId = $this->db->lastInsertRowID();
        if ($number === null) {
            return $itemId;
        }
        $volumeId = $this->db->querySingle("SELECT id FROM media_volumes WHERE media_title_id = $titleId AND number = 1");
        if (!is_int($volumeId)) {
            $this->db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ($titleId, 1, '2026-08-13', '2026-08-13')");
            $volumeId = $this->db->lastInsertRowID();
        }
        $this->db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ($volumeId, $titleId, $number, '2026-08-13', '2026-08-13')");
        $entryId = $this->db->lastInsertRowID();
        $this->db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ($entryId, $itemId, $titleId, 1, '2026-08-13')");

        return $itemId;
    }

    private function file(int $itemId, int $libraryId, string $path, int $size, ?string $deletedAt, ?string $reason): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (:item, :library, :path, :filename, :extension, :size, 1790000000, :created_at, :deleted_at, :reason)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $stmt->bindValue(':library', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':filename', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':extension', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->bindValue(':size', $size, SQLITE3_INTEGER);
        $stmt->bindValue(':created_at', self::EARLY, SQLITE3_TEXT);
        $stmt->bindValue(':deleted_at', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':reason', $reason, $reason === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
    }

    private function now(): int
    {
        return strtotime('2026-11-15 20:00:00 UTC');
    }

    private function today(): LibraryListRequest
    {
        return LibraryListRequest::today(new \DateTimeZone('UTC'), $this->now(), LibraryListTrigger::Manual);
    }

    private function exporter(?string $dir = null): LibraryListExporter
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $config = $this->config($dir ?? $this->dir);
        $folder = new LibraryListFolder($config, LibraryPathGuardFactory::withRoots($this->libraryRoots));

        return new LibraryListExporter(
            new LibraryHistoryRepository($this->main, new SqliteRunnerFactory(), $logger, $handler),
            new LibraryListTitleFacts($this->main, new SqliteRunnerFactory(), $logger, $handler),
            $folder,
            new LibraryListArchive($folder, $logger),
            new DateFormatterFactory($config, new AutomaticSettings()),
            new TaskRegistry(),
            $config,
            $logger,
            $handler,
        );
    }

    private function archive(string $dir): LibraryListArchive
    {
        $config = $this->config($dir);

        return new LibraryListArchive(new LibraryListFolder($config, LibraryPathGuardFactory::empty()), self::createStub(LoggerInterface::class));
    }

    private function config(string $dir): Config
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturnCallback(static fn(string $key): string => $key === 'library_list_dir' ? $dir : '');
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => match ($key) {
                'general.timezone' => 'UTC',
                'general.date_format' => SettingsRegistry::defaultFor($key),
                default => SettingsRegistry::defaultFor($key),
            },
        );
        $config->method('settingInt')->willReturnCallback(fn(string $key): int => $key === 'backups.library_list_retention_count' ? $this->retention : 0);

        return $config;
    }

    /** @return list<list<string>> */
    private function readCsv(string $path): array
    {
        $text = file_get_contents($path);
        self::assertIsString($text);
        self::assertStringStartsWith("\xEF\xBB\xBF", $text);
        $rows = [];
        foreach (explode("\r\n", rtrim(substr($text, 3), "\r\n")) as $line) {
            $rows[] = array_map(static fn(?string $cell): string => $cell ?? '', str_getcsv($line, ',', '"', ''));
        }
        return $rows;
    }

    /** @return mixed */
    private function readJson(string $path): mixed
    {
        return json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function entries(string $dir): array
    {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }

}
