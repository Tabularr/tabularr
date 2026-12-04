<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V97CaseVariantPeople;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * v96 to v97: people whose names differ only by ASCII case merge into one row, unless the
 * rows carry two different MusicBrainz ids.
 *
 * The survivor holds the group's MusicBrainz id, else the most credits, else the lowest id.
 * Credits move to it, a credit it already holds is dropped, and the search index loses the
 * deleted rows through its trigger.
 */
final class V97CaseVariantPeopleTest extends TestCase
{
    private const string NOW = '2026-09-26 00:00:00';

    private MigrationFailureConnection $db;
    private SchemaDdlOperations $ddl;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(
            'CREATE TABLE people (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                musicbrainz_artist_id TEXT,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL
            )',
        );
        $this->db->exec(
            'CREATE TABLE media_title_people (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                person_id INTEGER NOT NULL REFERENCES people(id),
                role_kind TEXT NOT NULL,
                character_name TEXT,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                UNIQUE(media_title_id, person_id, role_kind)
            )',
        );
        $this->db->exec(
            'CREATE TABLE media_entry_people (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_entry_id INTEGER NOT NULL,
                person_id INTEGER NOT NULL REFERENCES people(id),
                role_kind TEXT NOT NULL,
                credit_detail TEXT,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
                UNIQUE(media_entry_id, person_id, role_kind)
            )',
        );
        foreach (GeneralSearchIndexSchema::ddl() as $sql) {
            if (str_contains($sql, 'fts5_search_people') || str_contains($sql, 'idx_people_name_nocase')) {
                $this->db->exec($sql);
            }
        }
        $this->db->exec('PRAGMA foreign_keys = ON');

        $this->logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($library, $this->logger);
    }

    /** Failed statements leave every schema object and row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->person(1, 'Actor');
        $this->person(2, 'ACTOR');
        $this->titleCredit(10, 1, 'actor');
        $this->titleCredit(10, 2, 'actor');
        $this->entryCredit(20, 2, 'performer');
        $this->db->exec('PRAGMA user_version = 96');
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V97CaseVariantPeople())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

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
        yield 'prepare-1' => ['prepare', 'UPDATE "media_entry_people"'];
        yield 'trigger-2' => ['trigger', 'CREATE TRIGGER reject_person BEFORE DELETE ON people BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testUncreditedVariantsMergeWhileOrphanCreditsAndNullMetadataRemain(): void
    {
        $this->person(2, 'Actor');
        $this->person(1, 'ACTOR');
        $this->db->exec('PRAGMA foreign_keys = OFF');
        $this->titleCredit(10, 404, 'actor');
        $this->db->exec('PRAGMA foreign_keys = ON');

        $this->apply();
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $this->apply();
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));

        self::assertSame(['id' => 1, 'name' => 'ACTOR', 'musicbrainz_artist_id' => null], $this->db->querySingle('SELECT id, name, musicbrainz_artist_id FROM people', true));
        self::assertSame(404, $this->integer('SELECT person_id FROM media_title_people'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsNinetySeven(): void
    {
        self::assertSame(97, (new V97CaseVariantPeople())->targetVersion());
    }

    public function testASpellingWithMoreCreditsAbsorbsTheOtherAndTheSharedCreditCollapses(): void
    {
        $this->person(1, 'Wong Kar-wai');
        $this->person(2, 'Wong Kar-Wai');
        $this->titleCredit(10, 1, 'director');
        $this->titleCredit(11, 1, 'director');
        $this->titleCredit(10, 2, 'director');
        $this->titleCredit(12, 2, 'writer');

        $this->apply();

        self::assertSame('1', $this->scalar('SELECT GROUP_CONCAT(id) FROM people'));
        self::assertSame(
            '10:director,11:director,12:writer',
            $this->scalar("SELECT GROUP_CONCAT(media_title_id || ':' || role_kind) FROM (SELECT * FROM media_title_people WHERE person_id = 1 ORDER BY media_title_id)"),
        );
        self::assertSame(3, $this->integer('SELECT COUNT(*) FROM media_title_people'));
    }

    public function testTheRowHoldingTheMusicBrainzIdSurvivesOverOneWithMoreCredits(): void
    {
        $this->person(4, 'ADIE');
        $this->person(5, 'Adie', 'mb-adie');
        foreach ([20, 21, 22] as $titleId) {
            $this->titleCredit($titleId, 4, 'actor');
        }
        $this->entryCredit(30, 5, 'performer');

        $this->apply();

        self::assertSame('5', $this->scalar('SELECT GROUP_CONCAT(id) FROM people'));
        self::assertSame('mb-adie', $this->scalar('SELECT musicbrainz_artist_id FROM people'));
        self::assertSame(3, $this->integer('SELECT COUNT(*) FROM media_title_people WHERE person_id = 5'));
        self::assertSame(1, $this->integer('SELECT COUNT(*) FROM media_entry_people WHERE person_id = 5'));
    }

    public function testAGroupWithTwoMusicBrainzIdsStaysApartWhole(): void
    {
        $this->person(1, 'LISA', 'mb-blackpink');
        $this->person(2, 'LiSA', 'mb-japan');
        $this->person(3, 'Lisa');
        $this->entryCredit(40, 3, 'performer');

        $this->apply();

        self::assertSame('1,2,3', $this->scalar('SELECT GROUP_CONCAT(id) FROM (SELECT id FROM people ORDER BY id)'));
        self::assertSame(3, $this->integer('SELECT person_id FROM media_entry_people'));
    }

    public function testRowsSharingOneMusicBrainzIdMergeIntoTheOneWithMoreCredits(): void
    {
        $this->person(1, 'alt-J', 'mb-altj');
        $this->person(2, 'Alt-J', 'mb-altj');
        $this->entryCredit(50, 2, 'performer');

        $this->apply();

        self::assertSame('2', $this->scalar('SELECT GROUP_CONCAT(id) FROM people'));
        self::assertSame(2, $this->integer('SELECT person_id FROM media_entry_people'));
    }

    public function testEqualCreditsKeepTheLowestIdAndEntryCreditsCollapse(): void
    {
        $this->person(8, 'Sam The Sham');
        $this->person(6, 'Sam the Sham');
        $this->entryCredit(60, 6, 'composer');
        $this->entryCredit(60, 8, 'composer');

        $this->apply();

        self::assertSame('6', $this->scalar('SELECT GROUP_CONCAT(id) FROM people'));
        self::assertSame(1, $this->integer('SELECT COUNT(*) FROM media_entry_people'));
        self::assertSame(6, $this->integer('SELECT person_id FROM media_entry_people'));
    }

    public function testCaseOutsideAsciiIsLeftAsTheLookupLeavesIt(): void
    {
        $this->person(1, 'Émile');
        $this->person(2, 'émile');

        $this->apply();

        self::assertSame(2, $this->integer('SELECT COUNT(*) FROM people'));
    }

    public function testTheSearchIndexLosesTheDeletedRows(): void
    {
        $this->person(1, 'Yuen Woo-Ping');
        $this->person(2, 'Yuen Woo-ping');
        $this->person(3, 'Someone Else');
        $this->titleCredit(10, 1, 'director');

        $this->apply();

        self::assertSame('1', $this->scalar("SELECT GROUP_CONCAT(rowid) FROM fts5_search_people WHERE fts5_search_people MATCH 'woo'"));
        self::assertSame('ok', $this->scalar("SELECT 'ok' FROM fts5_search_people WHERE fts5_search_people MATCH 'someone'"));
        $this->db->exec("INSERT INTO fts5_search_people(fts5_search_people, rank) VALUES ('integrity-check', 1)");
        self::assertSame(0, $this->db->lastErrorCode(), $this->db->lastErrorMsg());
    }

    public function testADatabaseWithoutThePeopleTablesIsANoOp(): void
    {
        $this->db->exec('DROP TABLE media_entry_people');

        $result = (new V97CaseVariantPeople())->apply($this->db, $this->ddl, $this->logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testItReportsTheMergedAndKeptGroups(): void
    {
        $this->person(1, 'Beck', 'mb-beck');
        $this->person(2, 'BECK');
        $this->person(3, 'Exile', 'mb-us');
        $this->person(4, 'EXILE', 'mb-jp');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Merged 1 group(s) of people whose names differ only by case, removing 1 row(s) and 0 duplicate credit(s). 1 group(s) with different MusicBrainz IDs stay apart.',
            'V97CaseVariantPeople',
        );

        $result = (new V97CaseVariantPeople())->apply($this->db, $this->ddl, $logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function apply(): void
    {
        $result = (new V97CaseVariantPeople())->apply($this->db, $this->ddl, $this->logger);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function person(int $id, string $name, ?string $mb = null): void
    {
        $statement = $this->db->prepare('INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at) VALUES (:id, :name, :mb, :now, :now)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $statement->bindValue(':mb', $mb, $mb === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':now', self::NOW, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
    }

    private function titleCredit(int $titleId, int $personId, string $role): void
    {
        $this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) VALUES ({$titleId}, {$personId}, '{$role}', '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function entryCredit(int $entryId, int $personId, string $role): void
    {
        $this->db->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at) VALUES ({$entryId}, {$personId}, '{$role}', '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function scalar(string $sql): string
    {
        return Cast::toString($this->db->querySingle($sql));
    }

    private function integer(string $sql): int
    {
        return Cast::toInt($this->db->querySingle($sql));
    }
}
