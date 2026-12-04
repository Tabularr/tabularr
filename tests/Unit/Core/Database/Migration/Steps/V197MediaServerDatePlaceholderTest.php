<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V197MediaServerDatePlaceholder;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V197 clears a date or year below 1000 on Jellyfin's and Emby's media server rows, and the
 * merged entry and title values those rows gave.
 *
 * Plex's rows and a merged value no family row holds keep their value, applying twice changes
 * nothing, and a failing statement leaves the v196 database as it was.
 */
final class V197MediaServerDatePlaceholderTest extends TestCase
{
    private const string CLEARED = 'Cleared a date below year 1000 on 4 media server entries and 2 media server titles.';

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
            CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_title_id INTEGER, release_date TEXT);
            CREATE TABLE mediaserver_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER, service TEXT, year INTEGER, originally_available_at TEXT);
            CREATE TABLE mediaserver_entries (id INTEGER PRIMARY KEY, media_entry_id INTEGER, service TEXT, originally_available_at TEXT);
            INSERT INTO media_titles (id, kind, release_year) VALUES
                (1, 'album', 2018), (2, 'movie', 1), (3, 'movie', 1), (4, 'album', 1);
            INSERT INTO media_title_details (media_title_id, release_date) VALUES
                (1, '2018-03-02 00:00:00'), (2, '0001-01-01 00:00:00'), (3, '0001-01-01 00:00:00'), (4, '0001-01-01 00:00:00');
            INSERT INTO mediaserver_titles (id, media_title_id, service, year, originally_available_at) VALUES
                (1, 1, 'jellyfin', 2018, '2018-03-02 00:00:00'),
                (2, 2, 'emby', 1, '0001-01-01 00:00:00'),
                (3, 3, 'plex', 1, '0001-01-01 00:00:00'),
                (4, 1, 'jellyfin', 0, '2018-03-02 00:00:00');
            INSERT INTO media_entries (id, media_title_id, release_date) VALUES
                (1, 1, '0001-01-01 07:53:00'), (2, 1, '1974-10-06 00:00:00'), (3, 1, '0001-01-01 00:00:00');
            INSERT INTO mediaserver_entries (id, media_entry_id, service, originally_available_at) VALUES
                (1, 1, 'jellyfin', '0001-01-01 07:53:00'),
                (2, 2, 'jellyfin', '1974-10-06 00:00:00'),
                (3, 3, 'plex', '0001-01-01 00:00:00'),
                (4, 1, 'emby', '0001-01-01 07:53:00'),
                (5, 2, 'emby', '0999-12-31 00:00:00'),
                (6, NULL, 'jellyfin', '0001-01-01 07:53:00');
            SQL);
    }

    public function testItTargetsOneHundredNinetySeven(): void
    {
        self::assertSame(197, (new V197MediaServerDatePlaceholder())->targetVersion());
    }

    /** Only the family's rows, and the merged values they gave, lose a date below year 1000. */
    public function testItClearsTheFamilysDatesBelowOneThousandOnly(): void
    {
        $result = $this->run197();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(self::CLEARED, $result->getMessage());
        self::assertSame([self::CLEARED], $this->infos);
        self::assertSame(
            [[1, 1, 'jellyfin', null], [2, 2, 'jellyfin', '1974-10-06 00:00:00'], [3, 3, 'plex', '0001-01-01 00:00:00'], [4, 1, 'emby', null], [5, 2, 'emby', null], [6, null, 'jellyfin', null]],
            $this->rows('SELECT id, media_entry_id, service, originally_available_at FROM mediaserver_entries'),
        );
        self::assertSame(
            [[1, null], [2, '1974-10-06 00:00:00'], [3, '0001-01-01 00:00:00']],
            $this->rows('SELECT id, release_date FROM media_entries'),
            'A merged date only Plex gave keeps its value.',
        );
        self::assertSame(
            [[1, 'jellyfin', 2018, '2018-03-02 00:00:00'], [2, 'emby', null, null], [3, 'plex', 1, '0001-01-01 00:00:00'], [4, 'jellyfin', null, '2018-03-02 00:00:00']],
            $this->rows('SELECT id, service, year, originally_available_at FROM mediaserver_titles'),
        );
        self::assertSame([[1, 2018], [2, null], [3, 1], [4, 1]], $this->rows('SELECT id, release_year FROM media_titles'));
        self::assertSame(
            [[1, '2018-03-02 00:00:00'], [2, null], [3, '0001-01-01 00:00:00'], [4, '0001-01-01 00:00:00']],
            $this->rows('SELECT media_title_id, release_date FROM media_title_details'),
        );
    }

    public function testASecondRunChangesNothing(): void
    {
        self::assertTrue($this->run197()->isSuccess());
        $after = MigrationDatabaseSnapshot::read($this->db);

        $second = $this->run197();

        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame('Cleared a date below year 1000 on 0 media server entries and 0 media server titles.', $second->getMessage());
        self::assertSame([self::CLEARED], $this->infos, 'A run that clears nothing logs nothing.');
        self::assertSame($after, MigrationDatabaseSnapshot::read($this->db));
    }

    /** The last update fails after the first four ran, and the rollback undoes them. */
    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->db->failNext('prepare', 'UPDATE mediaserver_titles');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run197();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        self::assertSame([], $this->infos);
    }

    /** @return Result<null> */
    private function run197(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string|array $message): void {
            $this->infos[] = is_string($message) ? $message : implode(' ', array_map(Cast::toString(...), $message));
        });
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V197MediaServerDatePlaceholder())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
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
