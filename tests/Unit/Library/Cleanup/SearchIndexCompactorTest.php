<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\SearchIndexCompactor;
use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for the FTS5 index bloat a purge leaves behind.
 *
 * The bug these pin: the search indexes are external-content, so deleting a canonical
 * row makes the triggers append a delete marker rather than erase the posting. An
 * emptied index therefore ends up BIGGER than a populated one, and `VACUUM` cannot
 * recover it because those pages never reach the freelist. On the live library that was
 * 65.3 MB of a 68.6 MB file, sitting behind three indexes reporting zero rows.
 *
 * These tests build the indexes from the real {@see GeneralSearchIndexSchema} DDL rather
 * than a hand-rolled copy, so an index that changes shape, or a fourth one that gets
 * added. Is exercised here automatically.
 */
final class SearchIndexCompactorTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        // Exceptions stay OFF, matching the real library connection: the statement
        // runner's failure handling reads prepare() === false, and a connection that
        // throws instead would make the failure test below prove nothing about
        // production.
        $this->db = new SqliteConnection(':memory:');

        // The canonical tables the five indexes take their content from. Only the
        // columns the FTS triggers read are needed.
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title_normalized TEXT, artist TEXT, imdb_id TEXT)');
        $this->db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->exec('CREATE TABLE media_title_names (id INTEGER PRIMARY KEY, name_normalized TEXT)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, filename TEXT)');

        foreach ([...GeneralSearchIndexSchema::ddl(), ...GeneralSearchIndexSchema::fileNameDdl()] as $statement) {
            $this->db->exec($statement);
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * The headline case: a purge empties the canonical tables, and without compaction
     * the index is left holding more shadow rows than it did when it was full.
     */
    public function testCompactCollapsesAnEmptiedIndexToItsEmptyState(): void
    {
        $this->seedRows(400);
        $populated = $this->shadowBytes('fts5_search_entries');
        self::assertGreaterThan(0, $populated, 'sanity: seeding must actually populate the index');

        $this->purgeRows();

        // The bug, stated as an assertion: emptying the index GREW it on disk.
        self::assertSame(0, $this->ftsRowCount('fts5_search_entries'), 'the index must be logically empty');
        self::assertGreaterThan(
            $populated,
            $this->shadowBytes('fts5_search_entries'),
            'FTS5 records deletes as appended markers, so an emptied index occupies more than a full one — '
            . 'if this ever stops being true the compactor is solving a problem that no longer exists',
        );

        $result = $this->createCompactor()->compact();

        self::assertTrue($result->isSuccess());
        self::assertSame(count(GeneralSearchIndexSchema::tableNames()), $result->getValue());

        // The empty-state size is a handful of bytes per index (the structure record),
        // not a fixed row count. Fts5_search_titles carries two columns and settles on
        // more rows than the single-column pair. Bytes are what the bug was measured in.
        foreach (GeneralSearchIndexSchema::tableNames() as $table) {
            self::assertSame(0, $this->ftsRowCount($table), $table . ' must stay logically empty');
            self::assertLessThan(
                512,
                $this->shadowBytes($table),
                $table . ' must collapse to its empty state, not merely report zero rows',
            );
        }
    }

    /**
     * A purge that removes some rows must leave the survivors searchable. Compaction
     * drops delete markers, never live postings.
     */
    public function testCompactPreservesRowsThatSurvivedAPartialPurge(): void
    {
        $this->seedRows(200);
        $this->db->exec('DELETE FROM media_entries WHERE id <= 100');

        self::assertSame(100, $this->ftsRowCount('fts5_search_entries'));

        self::assertTrue($this->createCompactor()->compact()->isSuccess());

        self::assertSame(100, $this->ftsRowCount('fts5_search_entries'), 'survivors must remain indexed');
        self::assertSame(
            0,
            $this->matchCount('fts5_search_entries', 'entry42'),
            'a purged row must not come back',
        );
        self::assertSame(
            1,
            $this->matchCount('fts5_search_entries', 'entry142'),
            'a surviving row must still be findable after compaction',
        );
    }

    /** Compaction is maintenance: running it repeatedly, or on a clean index, is a no-op. */
    public function testCompactIsIdempotentAndSafeOnAnUntouchedIndex(): void
    {
        $compactor = $this->createCompactor();

        self::assertTrue($compactor->compact()->isSuccess(), 'a never-populated index must compact cleanly');

        $this->seedRows(50);
        self::assertTrue($compactor->compact()->isSuccess());
        $once = $this->shadowRowCount('fts5_search_entries');

        self::assertTrue($compactor->compact()->isSuccess());
        self::assertSame($once, $this->shadowRowCount('fts5_search_entries'), 'a second pass must change nothing');
        self::assertSame(50, $this->ftsRowCount('fts5_search_entries'));
    }

    /**
     * A broken index must be reported, not swallowed, and must not stop the other
     * indexes from being reclaimed, since they are independent.
     *
     * The break is the content table going missing, which is what `rebuild` reads: it
     * fails inside execute (where the runner suppresses SQLite's PHP warning and hands
     * back a Result) rather than at prepare, so this asserts on the failure path
     * without the test itself emitting a warning.
     */
    public function testCompactReportsFailureButStillReclaimsTheOtherIndexes(): void
    {
        $this->seedRows(100);
        $this->purgeRows();
        $this->db->exec('DROP TRIGGER fts5_search_entries_ai');
        $this->db->exec('DROP TRIGGER fts5_search_entries_ad');
        $this->db->exec('DROP TRIGGER fts5_search_entries_au');
        $this->db->exec('DROP TABLE media_entries');

        $result = $this->createCompactor()->compact();

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('fts5_search_entries', $result->getMessage());

        self::assertLessThan(512, $this->shadowBytes('fts5_search_titles'), 'the surviving indexes still compact');
        self::assertLessThan(512, $this->shadowBytes('fts5_search_people'));
    }

    /** A purge of a few rows merges the index it touched, which then matches its table and finds the same rows. */
    public function testAPurgeOfAFewRowsMergesTheIndexItTouched(): void
    {
        $this->seedRows(200);
        $compactor = $this->createCompactor();
        $before = $compactor->rowCounts()->getValue();
        $this->db->exec('DELETE FROM media_entries WHERE id IN (7, 42)');
        $grown = $this->shadowBytes('fts5_search_entries');

        $result = $compactor->compactAfterRemoving($before);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            ['fts5_search_titles' => 'none', 'fts5_search_title_names' => 'none', 'fts5_search_entries' => 'optimize', 'fts5_search_people' => 'none', 'fts5_search_file_names' => 'none'],
            $result->getValue(),
        );
        self::assertLessThan($grown, $this->shadowBytes('fts5_search_entries'), 'The merge drops the delete markers.');
        $this->assertEveryIndexMatchesItsTable();
        self::assertSame(0, $this->matchCount('fts5_search_entries', 'entry42'));
        self::assertSame(1, $this->matchCount('fts5_search_entries', 'entry142'));
        self::assertSame(198, $this->matchCount('fts5_search_entries', 'common'));
    }

    /** A purge that emptied an index rebuilds it to the empty state. */
    public function testAPurgeThatEmptiedAnIndexRebuildsIt(): void
    {
        $this->seedRows(200);
        $compactor = $this->createCompactor();
        $before = $compactor->rowCounts()->getValue();
        $this->purgeRows();

        $result = $compactor->compactAfterRemoving($before);

        self::assertTrue($result->isSuccess());
        self::assertSame('rebuild', $result->getValue()['fts5_search_entries']);
        self::assertSame('none', $result->getValue()['fts5_search_title_names'], 'An index whose table held nothing is left alone.');
        self::assertLessThan(512, $this->shadowBytes('fts5_search_entries'));
        $this->assertEveryIndexMatchesItsTable();
    }

    /** An index whose count before is unknown is merged, which is right whatever the share. */
    public function testAnIndexWithoutACountBeforeIsMerged(): void
    {
        $this->seedRows(20);
        $this->purgeRows();

        $result = $this->createCompactor()->compactAfterRemoving([]);

        self::assertTrue($result->isSuccess());
        self::assertSame(array_fill_keys(GeneralSearchIndexSchema::tableNames(), 'optimize'), $result->getValue());
        $this->assertEveryIndexMatchesItsTable();
    }

    /** @return iterable<string, array{?int, ?int, string}> */
    public static function counts(): iterable
    {
        yield 'nothing removed' => [100, 100, 'none'];
        yield 'rows added meanwhile' => [100, 120, 'none'];
        yield 'an empty table' => [0, 0, 'none'];
        yield 'one row of a hundred' => [100, 99, 'optimize'];
        yield 'just under the share' => [1000, 51, 'optimize'];
        yield 'the share' => [1000, 50, 'rebuild'];
        yield 'all of it' => [100, 0, 'rebuild'];
        yield 'no count before' => [null, 0, 'optimize'];
        yield 'no count after' => [100, null, 'optimize'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('counts')]
    public function testTheCommandFollowsTheShareRemoved(?int $before, ?int $after, string $command): void
    {
        self::assertSame($command, SearchIndexCompactor::commandAfterRemoving($before, $after));
    }

    // helpers

    private function assertEveryIndexMatchesItsTable(): void
    {
        foreach (GeneralSearchIndexSchema::tableNames() as $table) {
            self::assertTrue($this->db->exec("INSERT INTO {$table}({$table}, rank) VALUES ('integrity-check', 1)"), $table . ': ' . $this->db->lastErrorMsg());
        }
    }

    private function createCompactor(): SearchIndexCompactor
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return new SearchIndexCompactor(
            $mainDatabase,
            new SqliteRunnerFactory(),
            new ResultHandler($logger),
            $logger,
        );
    }

    private function seedRows(int $count): void
    {
        $this->db->exec('BEGIN');
        for ($i = 1; $i <= $count; $i++) {
            $this->db->exec("INSERT INTO media_titles (id, title_normalized, artist) VALUES ({$i}, 'title{$i} common word', 'artist{$i}')");
            $this->db->exec("INSERT INTO media_entries (id, name) VALUES ({$i}, 'entry{$i} common word')");
            $this->db->exec("INSERT INTO people (id, name) VALUES ({$i}, 'person{$i} common word')");
        }
        $this->db->exec('COMMIT');
    }

    private function purgeRows(): void
    {
        $this->db->exec('DELETE FROM media_titles');
        $this->db->exec('DELETE FROM media_entries');
        $this->db->exec('DELETE FROM people');
    }

    /** Rows in the index's `_data` shadow table. The thing that grows on delete. */
    private function shadowRowCount(string $table): int
    {
        return (int) $this->db->querySingle("SELECT COUNT(*) FROM {$table}_data");
    }

    /** Bytes the index physically occupies. The unit the live-database bug was measured in. */
    private function shadowBytes(string $table): int
    {
        return (int) $this->db->querySingle("SELECT COALESCE(SUM(length(block)), 0) FROM {$table}_data");
    }

    private function ftsRowCount(string $table): int
    {
        return (int) $this->db->querySingle("SELECT COUNT(*) FROM {$table}");
    }

    private function matchCount(string $table, string $term): int
    {
        return (int) $this->db->querySingle("SELECT COUNT(*) FROM {$table} WHERE {$table} MATCH '{$term}'");
    }
}
