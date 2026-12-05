<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Rename\ShortenedFileNameRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * A shortened file is found by the path it has now, a later shortening of the same path replaces
 * its record, and a moved title folder carries the records of its files along.
 */
final class ShortenedFileNameRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private ShortenedFileNameRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(CurrentSchema::mediaFileShortenedNamesDdl());
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $this->repository = new ShortenedFileNameRepository($database, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAShortenedFileIsFoundByItsPathAndALaterShorteningReplacesItsRecord(): void
    {
        self::assertSucceeded($this->repository->record('/media/Show (2024)/S01/Show - S01E01 - A Lo....mkv', 'Show - S01E01 - A Long Title.mkv', '2026-12-05 10:00:00'));
        self::assertSucceeded($this->repository->record('/media/Show (2024)/S01/Show - S01E01 - A Lo....mkv', 'Show - S01E01 - A Longer Title.mkv', '2026-12-05 11:00:00'));

        self::assertSame(
            ['/media/Show (2024)/S01/Show - S01E01 - A Lo....mkv' => 'Show - S01E01 - A Longer Title.mkv'],
            self::assertSucceeded($this->repository->shortenedAmong(['/media/Show (2024)/S01/Show - S01E01 - A Lo....mkv', '/media/Show (2024)/S01/Show - S01E02.mkv'])),
        );
        self::assertSame([], self::assertSucceeded($this->repository->shortenedAmong([])));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_shortened_names'));
    }

    /** The files below a moved folder keep their records under the new folder, and a folder that only starts with the same letters is left alone. */
    public function testAMovedFolderCarriesItsFilesRecords(): void
    {
        self::assertSucceeded($this->repository->record('/media/A Very Long Show (2024)/S01/e01....mkv', 'e01 long.mkv', '2026-12-05 10:00:00'));
        self::assertSucceeded($this->repository->record('/media/A Very Long Show (2024) Extra/e01....mkv', 'e01 long.mkv', '2026-12-05 10:00:00'));

        self::assertSucceeded($this->repository->moveFolder('/media/A Very Long Show (2024)', '/media/A Very... (2024)'));

        self::assertSame(
            ['/media/A Very Long Show (2024) Extra/e01....mkv', '/media/A Very... (2024)/S01/e01....mkv'],
            array_column(self::rows($this->db, 'SELECT file_path FROM media_file_shortened_names ORDER BY file_path'), 'file_path'),
        );
    }

    /** @return list<array<string, mixed>> */
    private static function rows(SqliteConnection $db, string $sql): array
    {
        $result = $db->query($sql);
        self::assertNotFalse($result);
        $rows = $result->fetchAll(SQLITE3_ASSOC);
        self::assertNotFalse($rows);

        return $rows;
    }
}
