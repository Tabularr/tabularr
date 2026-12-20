<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\FileHistoryIdentities;
use App\Web\Repositories\FileHistoryRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** File history groups unmatched versions by episode or normalized filename. */
final class FileHistoryRepositoryMutationTest extends TestCase
{
    private SqliteConnection $db;
    private FileHistoryRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        foreach ([
            "ATTACH DATABASE ':memory:' AS runtime",
            "CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER, kind TEXT NOT NULL DEFAULT 'media', extra_key TEXT, media_title_extra_id INTEGER, video_item_id INTEGER, part_number INTEGER NOT NULL DEFAULT 1)",
            'CREATE TABLE media_titles (id INTEGER PRIMARY KEY, kind TEXT)',
            'CREATE TABLE media_volumes (id INTEGER PRIMARY KEY, number INTEGER)',
            'CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_volume_id INTEGER, media_title_id INTEGER, number INTEGER)',
            'CREATE TABLE media_entry_item_spans (media_entry_id INTEGER, media_item_id INTEGER, position INTEGER)',
            'CREATE TABLE media_entry_items (media_item_id INTEGER, media_entry_id INTEGER, position INTEGER)',
            'CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, file_path TEXT, filename TEXT, file_extension TEXT, file_size INTEGER, file_mtime INTEGER, created_at TEXT, deleted_at TEXT, deleted_reason TEXT, edge_hash BLOB)',
            'CREATE TABLE media_file_trash_entries (media_file_id INTEGER, trashed_path TEXT, deleted_at TEXT)',
            'CREATE TABLE media_file_snapshots (media_file_id INTEGER PRIMARY KEY, captured_at TEXT NOT NULL, snapshot_json TEXT NOT NULL)',
            'CREATE TABLE media_file_events (id INTEGER PRIMARY KEY, media_file_id INTEGER, new_media_file_id INTEGER, job_id INTEGER, kind TEXT, task_key TEXT, created_at TEXT)',
            'CREATE TABLE runtime.job_files (id INTEGER PRIMARY KEY, media_file_id INTEGER, new_media_file_id INTEGER, job_id INTEGER, status TEXT, created_at TEXT)',
            'CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT, status TEXT)',
            'INSERT INTO media_items (id, media_title_id) VALUES (1, 1)',
        ] as $sql) {
            self::assertTrue($this->db->exec($sql));
        }
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->repository = new FileHistoryRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), new FileHistoryIdentities($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function filenames(): iterable
    {
        yield 'season episode' => ['Show.S01E01.mkv', 'Show.s01e01.mp4', 'Show.S01E02.mkv'];
        yield 'episode alone' => ['Show E01.mkv', 'Show e01.mp4', 'Show E02.mkv'];
        yield 'normalized stem' => ['Movie  Name [old].mkv', 'movie name [new].mp4', 'Different.mkv'];
    }

    #[DataProvider('filenames')]
    public function testTheVersionsOfALineAreListedWhateverTheirNamesAndAnotherFileIsNot(string $first, string $second, string $other): void
    {
        $statement = $this->db->prepare('INSERT INTO media_files VALUES (:id, :line, :path, :name, :extension, :size, :mtime, :created, NULL, NULL, NULL)');
        self::assertNotFalse($statement);
        foreach ([$first, $second, $other] as $index => $filename) {
            $statement->bindValue(':id', $index + 1, SQLITE3_INTEGER);
            $statement->bindValue(':line', $index === 2 ? 2 : 1, SQLITE3_INTEGER);
            $statement->bindValue(':path', '/library/' . $filename, SQLITE3_TEXT);
            $statement->bindValue(':name', $filename, SQLITE3_TEXT);
            $statement->bindValue(':extension', pathinfo($filename, PATHINFO_EXTENSION), SQLITE3_TEXT);
            $statement->bindValue(':size', 123 + $index, SQLITE3_INTEGER);
            $statement->bindValue(':mtime', 456 + $index, SQLITE3_INTEGER);
            $statement->bindValue(':created', '2026-10-01 00:00:00', SQLITE3_TEXT);
            $written = $statement->execute();
            self::assertNotFalse($written);
            $written->finalize();
        }
        $statement->close();

        $result = $this->repository->fetchFileHistoryByMediaFileId(1);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $payload = $result->getValue();
        self::assertSame([2, 1], array_column($payload['files'], 'id'));
        self::assertSame([
            'id' => 1, 'media_item_id' => 1, 'file_path' => '/library/' . $first,
            'filename' => $first, 'file_extension' => 'mkv', 'file_size' => 123,
            'file_mtime' => 456, 'created_at' => '2026-10-01 00:00:00',
            'deleted_at' => null, 'deleted_reason' => null, 'trashed_path' => null, 'had_trash_copy' => false, 'has_snapshot' => false, 'line' => 'own', 'content' => '123:',
        ], $payload['files'][1]);
        self::assertSame([], $payload['task_rows']);
    }
}
