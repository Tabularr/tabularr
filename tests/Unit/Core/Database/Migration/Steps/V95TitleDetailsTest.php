<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\Steps\V95TitleDetails;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\MigrationV81Fixture;

/**
 * V95 moves the resolved title metadata into `media_title_details` on the v81 floor shape
 * walked to v94.
 *
 * Every moved value lands on its title's row, a title holding none gets no row, and the
 * `media_titles` rebuild keeps ids, the AUTOINCREMENT high-water mark, the search triggers,
 * the planner statistics and every reference to a title.
 */
final class V95TitleDetailsTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        MigrationV81Fixture::load($this->db);
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() < 95) {
                self::assertTrue($this->applyStep($step)->isSuccess(), $step::class);
            }
        }
        $this->seed();
    }

    /** Failed statements leave every schema object and row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {

        $this->db->exec('PRAGMA user_version = 94');
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V95TitleDetails())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        if ($statement !== 'BEGIN IMMEDIATE') {
            self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'exec-1' => ['exec', 'DROP TABLE media_titles'];
        yield 'prepare-2' => ['prepare', 'INSERT INTO sqlite_stat1'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testZeroValuesAndExistingOrphansSurviveTheTitleRebuild(): void
    {
        $this->exec("UPDATE media_titles SET title = 'alpha', rating_imdb = 0.0, status = '' WHERE id = 9");
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (2, 404, 'c', 'u')");
        $this->exec('PRAGMA foreign_keys = ON');

        $this->apply();
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $this->apply();
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));

        self::assertSame(['rating_imdb' => 0.0, 'status' => '', 'duration' => null], $this->row('SELECT rating_imdb, status, duration FROM media_title_details WHERE media_title_id = 9'));
        self::assertSame(404, $this->scalar('SELECT media_title_id FROM media_items WHERE id = 2'));
        self::assertSame('Alpha|alpha', $this->scalar("SELECT group_concat(title, '|') FROM (SELECT title FROM media_titles WHERE id IN (5, 9) ORDER BY id)"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsNinetyFive(): void
    {
        self::assertSame(95, (new V95TitleDetails())->targetVersion());
    }

    public function testEveryMovedValueLandsOnItsTitlesRow(): void
    {
        $this->apply();

        self::assertSame([
            'media_title_id' => 5,
            'release_date' => '2008-01-20',
            'original_language' => 'en',
            'status' => 'Ended',
            'duration' => 2820.0,
            'certification' => 'TV-MA',
            'genres_json' => '["Drama"]',
            'studio' => 'AMC',
            'rating_imdb' => 9.5,
            'rating_tmdb' => 8.9,
            'rating_rt_critic' => 96,
            'rating_rt_audience' => 97,
            'rating_metacritic' => 87,
            'release_kind' => null,
        ], $this->row('SELECT * FROM media_title_details WHERE media_title_id = 5'));
        self::assertSame('Album', $this->scalar('SELECT release_kind FROM media_title_details WHERE media_title_id = 6'));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM media_title_details WHERE media_title_id = 9'), 'A title with no moved value gets no row.');
    }

    public function testMediaTitlesKeepsOnlyItsIdentityColumns(): void
    {
        $this->apply();

        self::assertSame(V95TitleDetails::KEPT_COLUMNS, $this->columnsOf('media_titles'));
        self::assertSame(['media_title_id', ...V95TitleDetails::MOVED_COLUMNS], $this->columnsOf('media_title_details'));
        self::assertSame([
            'id' => 5, 'title' => 'Alpha', 'title_normalized' => 'alpha', 'title_path' => '/tv/Alpha',
            'release_year' => 2008, 'tvdb_id' => 81189, 'tmdb_id' => 1396, 'imdb_id' => 'tt0903747',
            'kind' => 'series', 'created_at' => 'c', 'updated_at' => 'u', 'artist' => null,
            'musicbrainz_artist_id' => null, 'musicbrainz_release_group_id' => null, 'musicbrainz_release_id' => null,
        ], $this->row('SELECT * FROM media_titles WHERE id = 5'));
    }

    public function testTheRebuildKeepsIdsTheSequenceTheTriggersAndEveryReference(): void
    {
        $this->apply();

        self::assertSame(3, $this->scalar('SELECT COUNT(*) FROM media_titles'));
        self::assertSame(40, $this->scalar("SELECT seq FROM sqlite_sequence WHERE name = 'media_titles'"));
        $this->exec("INSERT INTO media_titles (title_path, title_normalized, created_at, updated_at) VALUES ('/m/New', 'fresh title', 'x', 'x')");
        self::assertSame(41, $this->scalar("SELECT id FROM media_titles WHERE title_path = '/m/New'"));
        self::assertSame(41, $this->scalar("SELECT rowid FROM fts5_search_titles WHERE fts5_search_titles MATCH 'fresh'"));
        self::assertSame(1, $this->scalar("SELECT \"unique\" FROM pragma_index_list('media_titles') WHERE name = 'idx_media_titles_title_path'"));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM pragma_foreign_key_check'));
        self::assertSame(5, $this->scalar('SELECT media_title_id FROM media_items WHERE id = 1'));
    }

    public function testDeletingATitleDeletesItsDetails(): void
    {
        $this->apply();

        $this->exec('DELETE FROM media_items WHERE media_title_id = 5');
        $this->exec('DELETE FROM media_titles WHERE id = 5');

        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM media_title_details WHERE media_title_id = 5'));
    }

    public function testStatisticsSurviveTheRebuildAndTheSideTableGetsItsRowCount(): void
    {
        $this->apply();

        self::assertSame('3 1', $this->scalar("SELECT stat FROM sqlite_stat1 WHERE tbl = 'media_titles' AND idx = 'idx_media_titles_title_path'"));
        self::assertSame('3 2', $this->scalar("SELECT stat FROM sqlite_stat1 WHERE tbl = 'media_titles' AND idx = 'idx_media_titles_tvdb_id'"));
        self::assertSame('2', $this->scalar("SELECT stat FROM sqlite_stat1 WHERE tbl = 'media_title_details' AND idx IS NULL"));
    }

    public function testASecondRunChangesNothingAndForeignKeysStayOn(): void
    {
        $this->apply();
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $schema = $this->scalar('SELECT group_concat(name || sql, char(10)) FROM (SELECT name, sql FROM sqlite_master ORDER BY name)');
        $details = $this->scalar('SELECT COUNT(*) FROM media_title_details');

        $this->apply();
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));

        self::assertSame($schema, $this->scalar('SELECT group_concat(name || sql, char(10)) FROM (SELECT name, sql FROM sqlite_master ORDER BY name)'));
        self::assertSame($details, $this->scalar('SELECT COUNT(*) FROM media_title_details'));
        self::assertSame(1, $this->scalar('PRAGMA foreign_keys'));
    }

    private function seed(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_normalized, title_path, release_date, release_year,
                original_language, status, duration, tvdb_id, tmdb_id, imdb_id, certification, genres_json, kind,
                studio, rating_imdb, rating_tmdb, rating_rt_critic, rating_rt_audience, rating_metacritic,
                created_at, updated_at) VALUES
            (5, 'Alpha', 'alpha', '/tv/Alpha', '2008-01-20', 2008, 'en', 'Ended', 2820.0, 81189, 1396, 'tt0903747',
                'TV-MA', '[\"Drama\"]', 'series', 'AMC', 9.5, 8.9, 96, 97, 87, 'c', 'u')");
        $this->exec("INSERT INTO media_titles (id, title_path, release_kind, kind, artist, created_at, updated_at)
            VALUES (6, '/music/Beta', 'Album', 'album', 'Band', 'x', 'x')");
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (9, '/movies/Gamma', 'movie', 'x', 'x')");
        $this->exec("UPDATE sqlite_sequence SET seq = 40 WHERE name = 'media_titles'");
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 5, 'x', 'x')");
        $this->exec('ANALYZE');
        $this->exec('DELETE FROM sqlite_stat1');
        $this->exec("INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES
            ('media_titles', 'idx_media_titles_title_path', '3 1'),
            ('media_titles', 'idx_media_titles_tvdb_id', '3 2')");
    }

    private function apply(): void
    {
        $result = $this->applyStep(new V95TitleDetails());

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<mixed> */
    private function applyStep(MigrationStep $step): Result
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($mainDatabase, $logger), $logger);
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' | ' . $this->db->lastErrorMsg());
    }

    private function scalar(string $sql): mixed
    {
        return $this->db->querySingle($sql);
    }

    /** @return array<string, mixed> */
    private function row(string $sql): array
    {
        $row = $this->db->querySingle($sql, true);
        self::assertIsArray($row, $sql);
        $columns = [];
        foreach ($row as $column => $value) {
            $columns[(string) $column] = $value;
        }

        return $columns;
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        $names = [];
        $result = $this->db->query("SELECT name FROM pragma_table_info('{$table}') ORDER BY cid");
        self::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $names[] = RowCast::string($row['name'] ?? null);
        }
        $result->finalize();

        return $names;
    }
}
