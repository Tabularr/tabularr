<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Identity\PeopleRepository;
use App\Nfo\Source\NfoTitlePeopleAndNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A title's NFO credits, and the credits one provider connection wrote for it, are found by a
 * seek of the title, whatever the planner knows about the table.
 *
 * The provider's index of `media_title_people` holds every NFO credit of a library under one
 * value. A first scan has no statistics for the table, and the planner then preferred that index
 * to the seek by title, so the merge after the NFO read went through every NFO credit stored so
 * far once per title: 44 s for 40,000 titles and 129 s for 80,000 on a lab guest. The same index
 * holds every credit of one provider connection under one value, so the lookup behind a person's
 * decision that a provider does not hold a title would read all of that connection's credits. The
 * tests read the plans over a migrated database in each state of the statistics a scan passes
 * through.
 */
final class NfoTitlePeopleSeekTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-28 10:00:00';
    private const int CREDITS = 6000;
    private const string SEEK_BY_TITLE = 'idx_media_title_people_source_credit (media_title_id=?)';
    private const string EVERY_NFO_CREDIT = 'That index holds every NFO credit under one value, so each title would read them all.';
    private const string EVERY_PROVIDER_CREDIT = 'That index holds every credit of the connection under one value, so one title would read them all.';
    private const int CONNECTION = 7;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('nfo-title-people-seek');
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** @return array<string, array{bool, bool}> */
    public static function statesOfTheStatistics(): array
    {
        return [
            'an empty table and no statistics, as a first scan begins' => [false, false],
            'the credits of a first scan and no statistics yet' => [true, false],
            'the credits of a first scan and true statistics' => [true, true],
        ];
    }

    #[DataProvider('statesOfTheStatistics')]
    public function testClearingATitlesNfoCreditsSeeksTheTitle(bool $credits, bool $statistics): void
    {
        $this->prepare($credits, $statistics);

        $plan = $this->planOf($this->deleteSql(), [':id' => 5]);

        self::assertStringContainsString(self::SEEK_BY_TITLE, $plan);
        self::assertStringNotContainsString('idx_media_title_people_provider', $plan, self::EVERY_NFO_CREDIT);
    }

    #[DataProvider('statesOfTheStatistics')]
    public function testFindingTheTitlesThatHoldNfoCreditsSeeksEachTitle(bool $credits, bool $statistics): void
    {
        $this->prepare($credits, $statistics);
        $sql = (new \ReflectionMethod(NfoTitlePeopleAndNames::class, 'titlesSql'))->invoke(null, 'mt.id IN (1, 2, 3)');
        self::assertIsString($sql);

        $plan = $this->planOf($sql, [':series' => 'series']);

        self::assertMatchesRegularExpression('/SEARCH p USING (COVERING )?INDEX ' . preg_quote(self::SEEK_BY_TITLE, '/') . '/', $plan);
        self::assertStringNotContainsString('idx_media_title_people_provider', $plan, self::EVERY_NFO_CREDIT);
        self::assertStringNotContainsString('SCAN ', $plan);
    }

    #[DataProvider('statesOfTheStatistics')]
    public function testFindingATitlesCreditsFromOneProviderSeeksTheTitle(bool $credits, bool $statistics): void
    {
        $this->prepare($credits, $statistics, self::CONNECTION);

        $plan = $this->planOf($this->providerCreditsSql(), [':media_title_id' => 5, ':connection_id' => self::CONNECTION]);

        self::assertStringContainsString(self::SEEK_BY_TITLE, $plan);
        self::assertStringNotContainsString('idx_media_title_people_provider', $plan, self::EVERY_PROVIDER_CREDIT);
    }

    /** The lookup finds the title's credits from that one connection and none from another source. */
    public function testFindingATitlesCreditsFromOneProviderTakesNoOtherRow(): void
    {
        $this->prepare(true, false, self::CONNECTION);
        $now = self::NOW;
        $this->db()->exec(
            "INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id)
             VALUES (5, 2, 'director', 0, '$now', '$now', NULL), (5, 3, 'writer', 0, '$now', '$now', 0), (5, 4, 'producer', 0, '$now', '$now', 8)",
        );

        $statement = $this->db()->prepare($this->providerCreditsSql());
        self::assertNotFalse($statement);
        $statement->bindValue(':media_title_id', 5, SQLITE3_INTEGER);
        $statement->bindValue(':connection_id', self::CONNECTION, SQLITE3_INTEGER);
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $people = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $people[] = RowCast::int($row['person_id'] ?? null);
        }

        // Title 5's one credit from connection 7 names person 5 % 50 + 1.
        self::assertSame([6], $people);
    }

    /** The delete takes the title's NFO credits and no other row, as it did before the seek was pinned. */
    public function testClearingTakesTheTitlesNfoCreditsAndNoOtherRow(): void
    {
        $this->prepare(true, false);
        $now = self::NOW;
        $this->db()->exec(
            "INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id)
             VALUES (5, 2, 'director', 0, '$now', '$now', NULL), (5, 3, 'writer', 0, '$now', '$now', 7)",
        );
        $before = RowCast::int($this->db()->querySingle('SELECT COUNT(*) FROM media_title_people'));

        $statement = $this->db()->prepare($this->deleteSql());
        self::assertNotFalse($statement);
        $statement->bindValue(':id', 5, SQLITE3_INTEGER);
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $people = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $people[] = RowCast::int($row['person_id'] ?? null);
        }

        // Title 5's one NFO credit names person 5 % 50 + 1.
        self::assertSame([6], $people);
        self::assertSame($before - 1, RowCast::int($this->db()->querySingle('SELECT COUNT(*) FROM media_title_people')));
        self::assertSame(2, RowCast::int($this->db()->querySingle('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 5')));
    }

    /**
     * The titles, 51 people, and one credit a title from the given source, which is 0 for an NFO
     * file, with or without statistics of the credits.
     */
    private function prepare(bool $credits, bool $statistics, int $source = 0): void
    {
        $count = self::CREDITS;
        $now = self::NOW;
        $this->db()->exec(
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < $count)
             INSERT INTO media_titles (title, title_path, kind, created_at, updated_at)
             SELECT 'Title ' || i, '/library/Title ' || i, 'movie', '$now', '$now' FROM n",
        );
        $this->db()->exec(
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 51)
             INSERT INTO people (name, created_at, updated_at) SELECT 'Person ' || i, '$now', '$now' FROM n",
        );
        if ($credits) {
            $this->db()->exec(
                "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < $count)
                 INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id)
                 SELECT i, i % 50 + 1, 'actor', 0, '$now', '$now', $source FROM n",
            );
        }
        if ($statistics) {
            $this->db()->exec('ANALYZE main.media_title_people');
        }
        $known = RowCast::int($this->db()->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'")) === 0
            ? 0
            : RowCast::int($this->db()->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = 'media_title_people'"));
        self::assertSame($statistics, $known > 0);
    }

    private function deleteSql(): string
    {
        $sql = (new \ReflectionClassConstant(PeopleRepository::class, 'NFO_TITLE_CREDITS_DELETE_SQL'))->getValue();
        self::assertIsString($sql);

        return $sql;
    }

    private function providerCreditsSql(): string
    {
        $sql = (new \ReflectionClassConstant(PeopleRepository::class, 'TITLE_PROVIDER_CREDITS_SQL'))->getValue();
        self::assertIsString($sql);

        return $sql;
    }

    /** @param array<string, int|string> $bindings */
    private function planOf(string $sql, array $bindings): string
    {
        $statement = $this->db()->prepare('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($statement);
        foreach ($bindings as $name => $value) {
            $statement->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $lines = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $lines[] = RowCast::string($row['detail'] ?? null);
        }

        return implode("\n", $lines);
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
