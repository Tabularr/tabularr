<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\Changes\ConnectionChangeMarks;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Web\Query\TransientCountMemo;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Counts survive unchanged marks and reject writes from either connection. */
final class TransientCountMemoTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testWritesOnEitherConnectionAndRacedCountsAreRejected(): void
    {
        $path = $this->createTemporaryDirectory('count-memo') . '/library.db';
        $db = new SqliteConnection($path);
        $other = new SqliteConnection($path);
        $db->exec('CREATE TABLE data (id INTEGER)');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $memo = new TransientCountMemo(new ConnectionChangeProbe($database, new SqliteRunnerFactory(), $logger, new ResultHandler($logger)));
        $memo->storeUnlessChanged('filter', $memo->readMarks(), 2, 1);
        self::assertSame(['total_files' => 2, 'total_dirs' => 1], $memo->find('filter', $memo->readMarks()));
        $db->exec('INSERT INTO data VALUES (1)');
        self::assertNull($memo->find('filter', $memo->readMarks()));
        $memo->storeUnlessChanged('filter', $memo->readMarks(), 3, 2);
        $other->exec('BEGIN');
        $other->exec('INSERT INTO data VALUES (2)');
        self::assertNotNull($memo->find('filter', $memo->readMarks()));
        $other->exec('COMMIT');
        self::assertNull($memo->find('filter', $memo->readMarks()));
        foreach ([$db, $other] as $writer) {
            $before = $memo->readMarks();
            $writer->exec('INSERT INTO data VALUES (3)');
            $memo->storeUnlessChanged('raced', $before, 4, 2);
            self::assertNull($memo->find('raced', $memo->readMarks()));
        }
        $other->close();
        $db->close();
    }

    /**
     * A count whose statement reads only counted tables, directly or through a TEMP set kept on
     * their counts, is kept across another connection's commit to a table it did not read, as a
     * scan's commits are, and dropped by a write to a table it read or when the connection lost
     * its TEMP tables.
     */
    public function testACountOfCountedTablesIsKeptAcrossACommitToAnotherTable(): void
    {
        $path = $this->createTemporaryDirectory('count-memo-counted') . '/library.db';
        $db = new SqliteConnection($path);
        $other = new SqliteConnection($path);
        foreach (['CREATE TABLE data (id INTEGER PRIMARY KEY AUTOINCREMENT, n INTEGER)', 'CREATE TABLE elsewhere (n INTEGER)', 'CREATE TEMP TABLE tbr_filter_set_id_0 (id INTEGER)', 'INSERT INTO data (n) VALUES (1)', 'INSERT INTO temp.tbr_filter_set_id_0 (id) SELECT id FROM data'] as $sql) {
            self::assertTrue($db->exec($sql), $sql);
        }
        foreach (TableChangeCounts::statements(['data' => ['columns' => null, 'inserts' => false]]) as $sql) {
            self::assertTrue($db->exec($sql), $sql);
        }
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $probe = new ConnectionChangeProbe($database, new SqliteRunnerFactory(), $logger, new ResultHandler($logger));
        $memo = new TransientCountMemo($probe);
        $direct = 'SELECT COUNT(*) FROM data WHERE n > 0';
        $throughSet = 'SELECT COUNT(*) FROM data WHERE id IN (SELECT id FROM tbr_filter_set_id_0)';
        $probe->keepTempSet('tbr_filter_set_id_0', ['main.data' => $probe->changeCounts()['main.data']['count'] ?? 0]);

        $memo->storeUnlessChanged('direct', $memo->readMarks(), 1, null, [$direct]);
        $memo->storeUnlessChanged('set', $memo->readMarks(), 1, null, [$throughSet]);
        self::assertTrue($other->exec('INSERT INTO elsewhere (n) VALUES (1)'));
        self::assertNotNull($memo->find('direct', $memo->readMarks(), false), 'A commit to a table the count did not read kept it.');
        self::assertNotNull($memo->find('set', $memo->readMarks(), false), 'A commit to a table the set did not read kept it.');

        self::assertTrue($other->exec('UPDATE data SET n = 2'));
        self::assertNull($memo->find('direct', $memo->readMarks(), false));
        self::assertNull($memo->find('set', $memo->readMarks(), false), 'The set was filled before the write, so the count it gave is gone too.');

        $memo->storeUnlessChanged('direct', $memo->readMarks(), 1, null, [$direct]);
        self::assertTrue($db->exec('DROP TABLE temp.tbr_transient_count_marker'));
        self::assertNull($memo->find('direct', $memo->readMarks(), false), 'A connection that lost its TEMP tables keeps no count.');
        $other->close();
        $db->close();
    }

    /**
     * The Media page's search finds a title by another name through the full-text index of
     * `media_title_names`, which its own triggers keep in step with that table. A total that reads
     * the index is kept as long as the title names are, across a write of this connection to a
     * TEMP table, as every request makes, and across a commit to a table it did not read, and is
     * dropped when a name changes. A total no count covers is counted again at every request.
     */
    public function testATotalThatReadsTheOtherNamesIndexIsKeptUntilANameChanges(): void
    {
        $path = $this->createTemporaryDirectory('count-memo-names') . '/library.db';
        $db = new SqliteConnection($path);
        $other = new SqliteConnection($path);
        foreach ([
            'CREATE TABLE media_titles (id INTEGER PRIMARY KEY AUTOINCREMENT, title_normalized TEXT, artist TEXT)',
            'CREATE TABLE media_title_names (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER NOT NULL, name_normalized TEXT NOT NULL)',
            'CREATE TABLE elsewhere (n INTEGER)',
            ...array_filter(GeneralSearchIndexSchema::ddl(), static fn(string $sql): bool => str_contains($sql, 'fts5_search_title_names')),
            "INSERT INTO media_titles (title_normalized) VALUES ('game of thrones')",
            "INSERT INTO media_title_names (media_title_id, name_normalized) VALUES (1, 'le trone de fer')",
        ] as $sql) {
            self::assertTrue($db->exec($sql), $sql);
        }
        foreach (TableChangeCounts::statements(['media_title_names' => ['columns' => null, 'inserts' => false], 'media_titles' => ['columns' => null, 'inserts' => false]]) as $sql) {
            self::assertTrue($db->exec($sql), $sql);
        }
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $memo = new TransientCountMemo(new ConnectionChangeProbe($database, new SqliteRunnerFactory(), $logger, new ResultHandler($logger)));
        $search = "SELECT COUNT(*) FROM media_titles mt WHERE mt.title_normalized LIKE '%trone%'
                     OR mt.id IN (SELECT n.media_title_id FROM media_title_names n
                                  WHERE n.id IN (SELECT rowid FROM fts5_search_title_names WHERE fts5_search_title_names MATCH '\"trone\"*'))";

        $memo->storeUnlessChanged('search', $memo->readMarks(), 1, null, [$search]);
        self::assertTrue($db->exec('CREATE TEMP TABLE IF NOT EXISTS tbr_request_scratch (n INTEGER)'));
        self::assertTrue($db->exec('INSERT INTO temp.tbr_request_scratch (n) VALUES (1)'));
        self::assertTrue($other->exec('INSERT INTO elsewhere (n) VALUES (1)'));
        self::assertNotNull($memo->find('search', $memo->readMarks(), false), 'The total of a search by another name was dropped though no name changed, so every request counts it again.');

        self::assertTrue($other->exec("INSERT INTO media_title_names (media_title_id, name_normalized) VALUES (1, 'trone')"));
        self::assertNull($memo->find('search', $memo->readMarks(), false), 'A new name kept a total it may change.');

        $memo->storeUnlessChanged('search', $memo->readMarks(), 1, null, [$search]);
        self::assertTrue($other->exec("UPDATE media_title_names SET name_normalized = 'a clash of kings' WHERE id = 1"));
        self::assertNull($memo->find('search', $memo->readMarks(), false), 'A changed name kept a total it may change.');
        $other->close();
        $db->close();
    }

    public function testAFileOnlyCountCannotStandInForAFolderCount(): void
    {
        $probe = self::createStub(ConnectionChangeProbe::class);
        $marks = new ConnectionChangeMarks(1, 0, 0);
        $probe->method('read')->willReturn($marks);
        $memo = new TransientCountMemo($probe);
        $memo->storeUnlessChanged('same-state', $marks, 4, null);
        self::assertNull($memo->find('same-state', $marks));
        $fileOnly = $memo->find('same-state', $marks, false);
        self::assertNotNull($fileOnly);
        self::assertSame(4, $fileOnly['total_files']);
        $memo->storeUnlessChanged('same-state', $marks, 4, 2);
        self::assertSame(['total_files' => 4, 'total_dirs' => 2], $memo->find('same-state', $marks));
    }

    /**
     * The files a count found stay known after a write drops the count, because they still say
     * how broad its filter is, which decides how the next count reads. A count that raced a write
     * is no total to show, yet its files say the same.
     */
    public function testTheFilesOfACountOutliveItsTotalForTheNextCountsPlan(): void
    {
        $probe = self::createStub(ConnectionChangeProbe::class);
        $before = new ConnectionChangeMarks(1, 0, 0);
        $after = new ConnectionChangeMarks(2, 0, 0);
        $probe->method('read')->willReturn($after);
        $memo = new TransientCountMemo($probe, 2);

        self::assertNull($memo->lastFiles('series'));
        $memo->storeUnlessChanged('series', $before, 336303, 19245);
        self::assertNull($memo->find('series', $after));
        self::assertSame(336303, $memo->lastFiles('series'));
        foreach (['one', 'two'] as $key) {
            $memo->storeUnlessChanged($key, $before, 1, 0);
        }
        self::assertNull($memo->lastFiles('series'));
    }

    public function testTheBoundEvictsTheOldestEntryAndProbeFailuresRejectCounts(): void
    {
        $probe = self::createStub(ConnectionChangeProbe::class);
        $marks = new ConnectionChangeMarks(1, 0, 0);
        $probe->method('read')->willReturn($marks);
        $memo = new TransientCountMemo($probe, 2);
        foreach (['one', 'two', 'three'] as $key) {
            $memo->storeUnlessChanged($key, $marks, 1, 0);
        }
        self::assertNull($memo->find('one', $marks));
        self::assertNotNull($memo->find('two', $marks));
        self::assertNotNull($memo->find('three', $marks));
        self::assertNull($memo->find('two', null));
        self::assertNull($memo->find('two', $marks));
        $memo->storeUnlessChanged('failed-before', null, 1, 0);
        self::assertNull($memo->find('failed-before', $marks));
        $failedProbe = self::createStub(ConnectionChangeProbe::class);
        $failedProbe->method('read')->willReturn(null);
        $failed = new TransientCountMemo($failedProbe);
        $failed->storeUnlessChanged('failed-after', $marks, 1, 0);
        self::assertNull($failed->find('failed-after', $marks));
    }
}
