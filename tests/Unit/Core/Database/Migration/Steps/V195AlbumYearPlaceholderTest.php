<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V195AlbumYearPlaceholder;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V195 clears a year or date below 1000 on Lidarr's rows, the album titles and their details.
 *
 * Every other row keeps its value, applying twice changes nothing, and a failing statement
 * leaves the v194 database as it was.
 */
final class V195AlbumYearPlaceholderTest extends TestCase
{
    private MigrationFailureConnection $db;

    /** @var list<string> */
    private array $infos = [];

    protected function setUp(): void
    {
        $this->infos = [];
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE media_titles (id INTEGER PRIMARY KEY, kind TEXT, release_year INTEGER);
            CREATE TABLE media_title_details (media_title_id INTEGER PRIMARY KEY, release_date TEXT);
            CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER, service TEXT, year INTEGER, release_date TEXT);
            INSERT INTO media_titles (id, kind, release_year) VALUES
                (1, 'album', 1), (2, 'album', 2018), (3, 'album', NULL), (4, 'series', 1), (5, 'movie', 999), (6, 'album', 0);
            INSERT INTO media_title_details (media_title_id, release_date) VALUES
                (1, '0001-01-01 00:00:00'), (2, '2018-03-02 00:00:00'), (3, ''), (4, '0001-01-01 00:00:00'), (6, '0999-12-31');
            INSERT INTO mediamanager_titles (id, media_title_id, service, year, release_date) VALUES
                (1, 1, 'lidarr', 1, '0001-01-01 00:00:00'),
                (2, 2, 'lidarr', 2018, '2018-03-02 00:00:00'),
                (3, 6, 'lidarr', NULL, '0001-01-01 00:00:00'),
                (4, 4, 'sonarr', 1, '0001-01-01 00:00:00'),
                (5, 3, 'lidarr', NULL, NULL);
            SQL);
    }

    public function testItTargetsOneHundredNinetyFive(): void
    {
        self::assertSame(195, (new V195AlbumYearPlaceholder())->targetVersion());
    }

    /** Only album titles, their details and Lidarr's rows lose a year below 1000. */
    public function testItClearsAlbumYearsBelowOneThousandOnly(): void
    {
        $result = $this->run195();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Cleared a year below 1000 on 2 albums.', $result->getMessage());
        self::assertSame(['Cleared a year below 1000 on 2 albums.'], $this->infos);
        self::assertSame([[1, 'album', null], [2, 'album', 2018], [3, 'album', null], [4, 'series', 1], [5, 'movie', 999], [6, 'album', null]], $this->rows('SELECT id, kind, release_year FROM media_titles'));
        self::assertSame([[1, null], [2, '2018-03-02 00:00:00'], [3, ''], [4, '0001-01-01 00:00:00'], [6, null]], $this->rows('SELECT media_title_id, release_date FROM media_title_details'));
        self::assertSame(
            [[1, 'lidarr', null, null], [2, 'lidarr', 2018, '2018-03-02 00:00:00'], [3, 'lidarr', null, null], [4, 'sonarr', 1, '0001-01-01 00:00:00'], [5, 'lidarr', null, null]],
            $this->rows('SELECT id, service, year, release_date FROM mediamanager_titles'),
        );
    }

    public function testASecondRunChangesNothing(): void
    {
        self::assertTrue($this->run195()->isSuccess());
        $after = MigrationDatabaseSnapshot::read($this->db);

        $second = $this->run195();

        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame('Cleared a year below 1000 on 0 albums.', $second->getMessage());
        self::assertSame(['Cleared a year below 1000 on 2 albums.'], $this->infos, 'A run that clears nothing logs nothing.');
        self::assertSame($after, MigrationDatabaseSnapshot::read($this->db));
    }

    /** The last update fails after the first two ran, and the rollback undoes them. */
    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->db->failNext('prepare', 'UPDATE media_titles SET release_year');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run195();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        self::assertSame([], $this->infos);
    }

    /** @return Result<null> */
    private function run195(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string|array $message): void {
            $this->infos[] = is_string($message) ? $message : implode(' ', array_map(Cast::toString(...), $message));
        });
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V195AlbumYearPlaceholder())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @return list<list<int|string|null>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql . ' ORDER BY 1');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_map(static fn(mixed $value): int|string|null => is_int($value) || $value === null ? $value : Cast::toString($value), $row);
        }

        return $rows;
    }
}
