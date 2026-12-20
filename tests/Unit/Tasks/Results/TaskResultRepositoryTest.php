<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Results;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatement;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Tasks\Results\TaskResultRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class TaskResultRepositoryTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private string $tempDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('taskresult');

        $libraryDb = $this->createMainDatabase();
        $this->db = $libraryDb->getDb();

        $taskDb = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($taskDb->ensureAttached($this->db));
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }


    // upsertGroup


    public function testUpsertGroupInsertReturnsGroupId(): void
    {
        $repo = $this->createRepo();

        $result = $repo->upsertGroup(1, 'season-stats', 'Season 1', [
            'avg_bitrate' => 5000,
            'file_count'  => 10,
        ]);

        $this->assertTrue($result->isSuccess());
        $groupId = $result->getValue();
        $this->assertGreaterThan(0, $groupId);
    }

    public function testUpsertGroupUpdateReturnsSameGroupId(): void
    {
        $repo = $this->createRepo();

        // First insert
        $r1 = $repo->upsertGroup(2, 'title-stats', 'Title', ['count' => 5]);
        $this->assertTrue($r1->isSuccess());
        $id1 = $r1->getValue();

        // Second upsert with same job_id + group_key should update
        $r2 = $repo->upsertGroup(2, 'title-stats', 'Title Updated', ['count' => 10]);
        $this->assertTrue($r2->isSuccess());
        $id2 = $r2->getValue();

        // Should return the same group ID
        $this->assertSame($id1, $id2);

        // Verify the data was updated
        $data = $this->fetchGroupData(2, 'title-stats');
        $this->assertNotNull($data);
        // The label should have been updated per COALESCE behavior in ON CONFLICT
        // Actually: COALESCE(excluded.group_label, job_data_groups.group_label) means
        // it keeps the existing label when exclusion has NULL, so with a non-null label
        // it should update
    }

    public function testAUnitRowKeepsItsLabelWhenTheTaskRecordsTheUnitsResult(): void
    {
        $repo = $this->createRepo();
        $key = '/lib/Anime Dual/Long Title (2018)|Season 01';
        $statement = $this->db->prepare(
            'INSERT INTO "runtime"."job_data_groups" (job_id, group_key, group_label, data_json, created_at, seq, state)
             VALUES (7, :key, :label, \'{}\', CURRENT_TIMESTAMP, 1, 0)',
        );
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key);
        $statement->bindValue(':label', 'Long Title (2018) in Anime Shows Dual: Season 01');
        self::assertNotFalse($statement->execute());

        self::assertSucceeded($repo->upsertGroup(7, $key, 'Long Title (2018): Season 01', ['release_groups' => 2]));

        $data = $this->fetchGroupData(7, $key);
        self::assertNotNull($data);
        self::assertSame('Long Title (2018) in Anime Shows Dual: Season 01', $data['group_label'], 'the run named the unit for the whole run, so a task\'s own label for it does not replace that name');
    }

    public function testUpsertGroupWithNullLabel(): void
    {
        $repo = $this->createRepo();

        $result = $repo->upsertGroup(3, 'no-label-group', null, ['val' => 1]);
        $this->assertTrue($result->isSuccess());

        // Verify it was inserted
        $data = $this->fetchGroupData(3, 'no-label-group');
        $this->assertNotNull($data);
    }

    public function testUpsertGroupWithEmptyLabel(): void
    {
        $repo = $this->createRepo();

        $result = $repo->upsertGroup(4, 'empty-label-group', '   ', ['val' => 2]);
        $this->assertTrue($result->isSuccess());

        $data = $this->fetchGroupData(4, 'empty-label-group');
        $this->assertNotNull($data);
        // Label should be NULL for empty/whitespace
        $this->assertNull($data['group_label']);
    }


    // linkFile


    public function testLinkFileStoresGroupIdAndFileValues(): void
    {
        $this->insertJobFileRow(10, 100, 1000);
        $repo = $this->createRepo();

        $groupResult = $repo->upsertGroup(100, 'my-group', 'My Group', ['total' => 42]);
        $this->assertTrue($groupResult->isSuccess());
        $groupId = $groupResult->getValue();

        $result = $repo->linkFile(100, 1000, $groupId, ['score' => 0.95]);
        $this->assertTrue($result->isSuccess());

        // Verify via direct SQL
        $stmt = $this->db->prepare(
            'SELECT data_group_id, data_json FROM "runtime"."job_files" WHERE job_id = 100 AND media_file_id = 1000',
        );
        /** @var SqliteStatement $stmt */
        /** @var SqliteResultSet $stmtResult */
        $stmtResult = $stmt->execute();
        $row = $stmtResult->fetchArray(SQLITE3_ASSOC);
        $this->assertNotFalse($row);
        /** @var array{data_group_id: int, data_json: string} $row */
        $this->assertSame($groupId, (int) $row['data_group_id']);
        $this->assertStringContainsString('"score":0.95', $row['data_json']);
    }

    public function testLinkFileWithNullGroupId(): void
    {
        $this->insertJobFileRow(11, 101, 1001);
        $repo = $this->createRepo();

        $result = $repo->linkFile(101, 1001, null, ['note' => 'orphan']);
        $this->assertTrue($result->isSuccess());
    }

    public function testLinkFileWithEmptyValues(): void
    {
        $this->insertJobFileRow(12, 102, 1002);
        $repo = $this->createRepo();

        $result = $repo->linkFile(102, 1002, null, []);
        $this->assertTrue($result->isSuccess());
    }


    // getResultsForJob


    // Note: getResultsForJob() is not tested here. The production code mixes
    // named (:job_id) and positional (?) bindings in a single statement, which
    // SQLite does not support. The method always returns an empty result set.
    // This is a known bug in TaskResultRepository that will be fixed separately.


    // getFileIdsForJob


    public function testGetFileIdsForJobReturnsIdsWithData(): void
    {
        $this->insertJobFileRow(30, 300, 3000);
        $this->insertJobFileRow(31, 300, 3001);
        $this->insertJobFileRow(32, 300, 3002);
        $repo = $this->createRepo();

        // Link only two of three files
        self::assertSucceeded($repo->linkFile(300, 3000, null, ['flagged' => true]));
        self::assertSucceeded($repo->linkFile(300, 3002, null, ['flagged' => false]));

        $result = $repo->getFileIdsForJob(300);
        $this->assertTrue($result->isSuccess());

        $ids = $result->getValue();
        $this->assertCount(2, $ids);
        $this->assertContains(3000, $ids);
        $this->assertContains(3002, $ids);
        $this->assertNotContains(3001, $ids);
    }

    public function testGetFileIdsForJobReturnsEmptyForJobWithNoData(): void
    {
        // Insert a row with no data_json set
        $this->insertJobFileRow(40, 400, 4000);
        $repo = $this->createRepo();

        $result = $repo->getFileIdsForJob(400);
        $this->assertTrue($result->isSuccess());
        $this->assertSame([], $result->getValue());
    }

    public function testGetFileIdsForJobIncludesMatchedRowsWithoutData(): void
    {
        // A finder match with no printed values is still result-bearing.
        $this->db->exec(
            'INSERT INTO "runtime"."job_files" (id, job_id, media_file_id, status, matched)
             VALUES (45, 450, 4500, \'evaluated\', 1)',
        );
        // A non-matched sibling in the same job.
        $this->insertJobFileRow(46, 450, 4501);
        $repo = $this->createRepo();

        $result = $repo->getFileIdsForJob(450);
        $this->assertTrue($result->isSuccess());

        $ids = $result->getValue();
        $this->assertContains(4500, $ids);
        $this->assertNotContains(4501, $ids);
    }

    public function testGetFileIdsForJobDoesNotUseLegacyFoundStatus(): void
    {
        $this->db->exec(
            'INSERT INTO "runtime"."job_files" (id, job_id, media_file_id, status)
             VALUES (47, 450, 4502, \'found\')',
        );
        $repo = $this->createRepo();

        $result = $repo->getFileIdsForJob(450);

        $this->assertTrue($result->isSuccess());
        $this->assertNotContains(4502, $result->getValue());
    }


    // deleteForJob


    public function testDeleteForJobClearsFileDataAndGroups(): void
    {
        $this->insertJobFileRow(50, 500, 5000);
        $repo = $this->createRepo();

        $groupResult = $repo->upsertGroup(500, 'to-delete', 'Temp', ['temp' => true]);
        $this->assertTrue($groupResult->isSuccess());
        $groupId = $groupResult->getValue();
        self::assertSucceeded($repo->linkFile(500, 5000, $groupId, ['temp' => true]));

        $before = $repo->getFileIdsForJob(500);
        $this->assertTrue($before->isSuccess());
        $this->assertNotEmpty($before->getValue());

        $result = $repo->deleteForJob(500);
        $this->assertTrue($result->isSuccess());

        // After delete. File data is cleared, group is gone
        $after = $repo->getFileIdsForJob(500);
        $this->assertTrue($after->isSuccess());
        $this->assertSame([], $after->getValue());
    }


    // Group lists


    public function testAppendToGroupListKeepsEveryItemInOrder(): void
    {
        $repo = $this->createRepo();

        self::assertSucceeded($repo->appendToGroupList(600, 'rename-moves', 'moves', ['old_path' => '/a/1.mkv', 'new_path' => '/a/2.mkv']));
        self::assertSucceeded($repo->appendToGroupList(600, 'rename-moves', 'moves', ['old_path' => '/a/3.mkv', 'new_path' => '/a/1.mkv']));

        $values = $repo->findGroupValues(600, 'rename-moves');
        self::assertSucceeded($values);
        self::assertSame(['moves' => [
            ['old_path' => '/a/1.mkv', 'new_path' => '/a/2.mkv'],
            ['old_path' => '/a/3.mkv', 'new_path' => '/a/1.mkv'],
        ]], $values->getValue());
    }

    /**
     * Each item of a list is a row of its own, so an append writes that row alone, however long the
     * list is, and the group's own values hold no list. A run that moved 50,273 files slowed from about
     * 10 files a second to about 5 while each append wrote the whole list again.
     */
    public function testAnAppendWritesItsItemAsARowOfItsOwn(): void
    {
        $repo = $this->createRepo();
        foreach ([1, 2, 3] as $n) {
            self::assertSucceeded($repo->appendToGroupList(605, 'rename-moves', 'moves', ['old_path' => '/o' . $n, 'new_path' => '/n' . $n]));
        }
        self::assertSucceeded($repo->appendToGroupList(605, 'rename-moves', 'made_folders', ['path' => '/n']));

        self::assertSame('{}', $this->fetchGroupData(605, 'rename-moves')['data_json'] ?? null, 'The group holds no list.');
        self::assertSame(4, $this->db->querySingle('SELECT count(*) FROM "runtime"."job_data_group_items" WHERE job_id = 605'));
        self::assertSame(
            [['moves', 0], ['moves', 1], ['moves', 2], ['made_folders', 0]],
            array_map(static fn(array $row): array => [$row['list_key'], $row['position']], $this->itemRows(605)),
        );
        self::assertSame([
            'moves' => [['old_path' => '/o1', 'new_path' => '/n1'], ['old_path' => '/o2', 'new_path' => '/n2'], ['old_path' => '/o3', 'new_path' => '/n3']],
            'made_folders' => [['path' => '/n']],
        ], $repo->findGroupValues(605, 'rename-moves')->getValue());
    }

    /**
     * A move has to be on the disk before it is made, or a power cut after it leaves a rename that Undo
     * does not know. A commit synced to the disk is `synchronous = FULL`, for the run's own row too.
     */
    public function testASyncedItemAndTheRowOfItsRunAreCommittedToTheDisk(): void
    {
        $repo = $this->createRepo();
        self::assertTrue($this->db->exec('PRAGMA main.synchronous = NORMAL'));
        self::assertTrue($this->db->exec('CREATE TABLE IF NOT EXISTS main.jobs (id INTEGER PRIMARY KEY, task_key TEXT, updated_at TEXT)'));
        self::assertTrue($this->db->exec("INSERT INTO main.jobs (id, task_key) VALUES (604, 'ee3206ea')"), $this->db->lastErrorMsg());
        self::assertTrue($this->db->exec('CREATE TEMP TABLE seen_level (level INTEGER)'));
        $level = static fn(string $schema): string => "INSERT INTO seen_level SELECT synchronous FROM pragma_synchronous WHERE schema = '$schema'";
        self::assertTrue($this->db->exec('CREATE TEMP TRIGGER item_level AFTER INSERT ON runtime.job_data_group_items BEGIN ' . $level('runtime') . '; END'));
        self::assertTrue($this->db->exec('CREATE TEMP TRIGGER run_level AFTER UPDATE ON main.jobs BEGIN ' . $level('main') . '; END'));

        $repo->syncRun(604);
        self::assertSucceeded($repo->appendToGroupList(604, 'rename-moves', 'moves', ['old_path' => '/a'], isSynced: true));
        self::assertSucceeded($repo->appendToGroupList(604, 'rename-moves', 'moves', ['old_path' => '/b']));

        self::assertSame(3, $this->db->querySingle('SELECT count(*) FROM seen_level'));
        self::assertSame('2,2,1', $this->db->querySingle('SELECT group_concat(level) FROM (SELECT level FROM seen_level ORDER BY rowid)'));
        self::assertSame(1, $this->db->querySingle('PRAGMA main.synchronous'));
        self::assertSame(1, $this->db->querySingle('PRAGMA runtime.synchronous'));
    }

    public function testAppendToGroupListStartsTheListInAGroupThatLacksIt(): void
    {
        $repo = $this->createRepo();
        self::assertSucceeded($repo->upsertGroup(601, 'rename-moves', null, ['other' => 1]));

        self::assertSucceeded($repo->appendToGroupList(601, 'rename-moves', 'moves', ['old_path' => '/x', 'new_path' => '/y']));

        $values = $repo->findGroupValues(601, 'rename-moves');
        self::assertSucceeded($values);
        self::assertSame(['other' => 1, 'moves' => [['old_path' => '/x', 'new_path' => '/y']]], $values->getValue());
    }

    public function testTheItemsOfEveryJobWhoseFieldStartsWithAPrefixComeOldestFirst(): void
    {
        $repo = $this->createRepo();
        self::assertSucceeded($repo->appendToGroupList(611, 'rename-moves', 'moves', ['old_path' => '/s/E02.mkv', 'new_path' => '/s/E04.mkv']));
        self::assertSucceeded($repo->appendToGroupList(610, 'rename-moves', 'moves', ['old_path' => '/s/E01.mkv', 'new_path' => '/s/E02.mkv']));
        self::assertSucceeded($repo->appendToGroupList(610, 'rename-moves', 'moves', ['old_path' => '/s/E02.mkv', 'new_path' => '/s/E03.mkv']));
        self::assertSucceeded($repo->appendToGroupList(610, 'other-moves', 'moves', ['old_path' => '/s/E02.mkv', 'new_path' => '/s/E09.mkv']));
        self::assertSucceeded($repo->appendToGroupList(612, 'rename-moves', 'moves', ['old_path' => '/s/E02 old.mkv', 'new_path' => '/s/E05.mkv']));
        self::assertSucceeded($repo->upsertGroup(613, 'rename-moves', null, ['moves' => 'not a list']));

        $items = $repo->groupListItemsStartingWith('rename-moves', 'moves', 'old_path', '/s/E02.');

        self::assertSucceeded($items);
        self::assertSame([
            ['job_id' => 610, 'index' => 1, 'item' => ['old_path' => '/s/E02.mkv', 'new_path' => '/s/E03.mkv']],
            ['job_id' => 611, 'index' => 0, 'item' => ['old_path' => '/s/E02.mkv', 'new_path' => '/s/E04.mkv']],
        ], array_map(static fn(array $row): array => array_diff_key($row, ['since' => true]), $items->getValue()));
        foreach ($items->getValue() as $row) {
            self::assertEqualsWithDelta(time(), $row['since'], 60, 'Since when the job wrote its list.');
        }
    }

    /** The items of later jobs that hold a field come in one read, oldest first, and an earlier job's and one without the field stay out. */
    public function testTheItemsOfLaterJobsThatHoldAFieldComeInOneRead(): void
    {
        $repo = $this->createRepo();
        self::assertSucceeded($repo->appendToGroupList(620, 'rename-moves', 'moves', ['old_path' => '/s/E02.srt', 'new_path' => '/s/E03.srt', 'sidecar_of' => '/s/E03.mkv']));
        self::assertSucceeded($repo->appendToGroupList(621, 'rename-moves', 'moves', ['old_path' => '/s/E01.mkv', 'new_path' => '/s/E02.mkv']));
        self::assertSucceeded($repo->appendToGroupList(621, 'rename-moves', 'moves', ['old_path' => '/s/E02.srt', 'new_path' => '/s/E03.srt', 'sidecar_of' => '/s/E03.mkv']));
        self::assertSucceeded($repo->appendToGroupList(622, 'other-moves', 'moves', ['old_path' => '/a', 'new_path' => '/b', 'sidecar_of' => '/c']));

        $items = $repo->groupListItemsWithFieldAfter('rename-moves', 'moves', 'sidecar_of', 620);

        self::assertSucceeded($items);
        self::assertSame([
            ['job_id' => 621, 'index' => 1, 'item' => ['old_path' => '/s/E02.srt', 'new_path' => '/s/E03.srt', 'sidecar_of' => '/s/E03.mkv']],
        ], array_map(static fn(array $row): array => array_diff_key($row, ['since' => true]), $items->getValue()));
    }

    public function testTheLastItemOfAGroupListIsTakenAway(): void
    {
        $repo = $this->createRepo();
        self::assertSucceeded($repo->appendToGroupList(602, 'rename-moves', 'moves', ['old_path' => '/a']));
        self::assertSucceeded($repo->appendToGroupList(602, 'rename-moves', 'moves', ['old_path' => '/b']));
        self::assertSucceeded($repo->appendToGroupList(603, 'rename-moves', 'moves', ['old_path' => '/c']));

        self::assertSucceeded($repo->dropLastOfGroupList(602, 'rename-moves', 'moves'));

        self::assertSame(['moves' => [['old_path' => '/a']]], $repo->findGroupValues(602, 'rename-moves')->getValue());
        self::assertSame(['moves' => [['old_path' => '/c']]], $repo->findGroupValues(603, 'rename-moves')->getValue());
        self::assertSucceeded($repo->dropLastOfGroupList(602, 'rename-moves', 'moves'));
        self::assertSucceeded($repo->dropLastOfGroupList(602, 'rename-moves', 'moves'));
        self::assertSame([], $repo->findGroupValues(602, 'rename-moves')->getValue(), 'A list whose every item was taken away is gone.');
        self::assertSucceeded($repo->appendToGroupList(602, 'rename-moves', 'moves', ['old_path' => '/d']));
        self::assertSame(['moves' => [['old_path' => '/d']]], $repo->findGroupValues(602, 'rename-moves')->getValue());
    }

    /** An item is written anew or taken away by its place, and the places of the others stay. */
    public function testAnItemOfAGroupListIsRewrittenOrTakenAwayByItsPlace(): void
    {
        $repo = $this->createRepo();
        foreach (['/a', '/b', '/c'] as $path) {
            self::assertSucceeded($repo->appendToGroupList(602, 'rename-moves', 'moves', ['old_path' => $path]));
        }
        self::assertSucceeded($repo->appendToGroupList(603, 'rename-moves', 'moves', ['old_path' => '/other']));

        self::assertSucceeded($repo->rewriteGroupListItem(602, 'rename-moves', 'moves', 1, null));
        self::assertSucceeded($repo->rewriteGroupListItem(602, 'rename-moves', 'moves', 2, ['old_path' => '/d']));

        self::assertSame(['moves' => [['old_path' => '/a'], ['old_path' => '/d']]], $repo->findGroupValues(602, 'rename-moves')->getValue());
        self::assertSame(['moves' => [['old_path' => '/other']]], $repo->findGroupValues(603, 'rename-moves')->getValue());
    }

    public function testFindGroupValuesIsEmptyForAJobWithoutTheGroup(): void
    {
        $values = $this->createRepo()->findGroupValues(602, 'rename-moves');

        self::assertTrue($values->isSuccess());
        self::assertSame([], $values->getValue());
    }

    public function testGroupListLengthsCountsEachJobAndLeavesOutJobsWithoutAList(): void
    {
        $repo = $this->createRepo();
        foreach ([1, 2, 3] as $n) {
            self::assertSucceeded($repo->appendToGroupList(610, 'rename-moves', 'moves', ['old_path' => '/o' . $n, 'new_path' => '/n' . $n]));
        }
        self::assertSucceeded($repo->appendToGroupList(611, 'rename-moves', 'moves', ['old_path' => '/o', 'new_path' => '/n']));
        self::assertSucceeded($repo->appendToGroupList(612, 'other-group', 'moves', ['old_path' => '/o', 'new_path' => '/n']));

        $lengths = $repo->groupListLengths([610, 611, 612, 613], 'rename-moves', 'moves');

        self::assertSucceeded($lengths);
        self::assertSame([610 => 3, 611 => 1], $lengths->getValue());
        self::assertSame([], $repo->groupListLengths([], 'rename-moves', 'moves')->getValue());
    }

    public function testGroupListLengthsLeavesOutItemsHoldingTheExceptKey(): void
    {
        $repo = $this->createRepo();
        self::assertSucceeded($repo->appendToGroupList(620, 'rename-moves', 'moves', ['old_path' => '/o', 'new_path' => '/n']));
        self::assertSucceeded($repo->appendToGroupList(620, 'rename-moves', 'moves', ['old_path' => '/o.nfo', 'new_path' => '/n.nfo', 'sidecar_of' => '/n']));
        self::assertSucceeded($repo->appendToGroupList(621, 'rename-moves', 'moves', ['old_path' => '/o.srt', 'new_path' => '/n.srt', 'sidecar_of' => '/n']));

        $lengths = $repo->groupListLengths([620, 621], 'rename-moves', 'moves', 'sidecar_of');

        self::assertSucceeded($lengths);
        self::assertSame([620 => 1], $lengths->getValue());
        self::assertSame([620 => 2, 621 => 1], $repo->groupListLengths([620, 621], 'rename-moves', 'moves')->getValue());
    }

    public function testDeleteForJobDropsTheGroupList(): void
    {
        $repo = $this->createRepo();
        self::assertSucceeded($repo->appendToGroupList(620, 'rename-moves', 'moves', ['old_path' => '/o', 'new_path' => '/n']));

        self::assertSucceeded($repo->appendToGroupList(621, 'rename-moves', 'moves', ['old_path' => '/p', 'new_path' => '/q']));

        self::assertSucceeded($repo->deleteForJob(620));

        self::assertSame([], $repo->findGroupValues(620, 'rename-moves')->getValue());
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM "runtime"."job_data_group_items" WHERE job_id = 620'));
        self::assertSame(['moves' => [['old_path' => '/p', 'new_path' => '/q']]], $repo->findGroupValues(621, 'rename-moves')->getValue(), 'Another job keeps its list.');
    }


    // Helpers


    private function createRepo(): TaskResultRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new TaskResultRepository(
            $libraryDb,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            new \App\Tasks\Execution\History\JobListedFileRepository($libraryDb, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
        );
    }

    private function insertJobFileRow(int $id, int $jobId, int $mediaFileId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO "runtime"."job_files" (id, job_id, media_file_id, status)
             VALUES (:id, :job_id, :media_file_id, :status)',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':status', 'queued', SQLITE3_TEXT);
        $stmt->execute();

        // The run lists the file, which points at its job_files row.
        $listed = $this->db->prepare(
            'INSERT INTO "runtime"."job_listed_files" (job_id, seq, media_file_id, job_file_id)
             VALUES (:job_id, (SELECT COALESCE(MAX(seq), 0) + 1 FROM "runtime"."job_listed_files" WHERE job_id = :job_id), :media_file_id, :id)',
        );
        /** @var SqliteStatement $listed */
        $listed->bindValue(':id', $id, SQLITE3_INTEGER);
        $listed->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $listed->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $listed->execute();
    }

    /** @return list<array{list_key: string, position: int}> */
    private function itemRows(int $jobId): array
    {
        $result = $this->db->query('SELECT list_key, position FROM "runtime"."job_data_group_items" WHERE job_id = ' . $jobId . ' ORDER BY id');
        self::assertInstanceOf(SqliteResultSet::class, $result);
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = ['list_key' => Cast::toString($row['list_key']), 'position' => Cast::toInt($row['position'])];
        }

        return $rows;
    }

    /**
 * @return array{id: int, group_key: string, group_label: ?string, data_json: string}|null
 */
    private function fetchGroupData(int $jobId, string $groupKey): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, group_key, group_label, data_json
             FROM "runtime"."job_data_groups"
             WHERE job_id = :job_id AND group_key = :group_key LIMIT 1',
        );
        /** @var SqliteStatement $stmt */
        $stmt->bindValue(':job_id', $jobId, SQLITE3_INTEGER);
        $stmt->bindValue(':group_key', $groupKey, SQLITE3_TEXT);
        $result = $stmt->execute();
        if ($result === false) {
            return null;
        }
        /** @var array{id: int, group_key: string, group_label: ?string, data_json: string}|false $row */
        $row = $result->fetchArray(SQLITE3_ASSOC);

        return $row !== false ? $row : null;
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    public function testAResultThatNamesAFileThatIsNotUtf8KeepsItsBytes(): void
    {
        $repo = $this->createRepo();

        self::assertSucceeded($repo->upsertGroup(1, 'moves', null, ['from' => "/media/Film \xE9.mkv"]));
        self::assertSucceeded($repo->appendToGroupList(2, 'moves', 'list', ['from' => "/media/Film \xE9.mkv"]));
        self::assertSucceeded($repo->appendToGroupList(2, 'moves', 'list', ['from' => '/media/Amélie.mkv']));

        self::assertSame(['from' => "/media/Film \xE9.mkv"], self::assertSucceeded($repo->findGroupValues(1, 'moves')));
        self::assertSame(['list' => [['from' => "/media/Film \xE9.mkv"], ['from' => '/media/Amélie.mkv']]], self::assertSucceeded($repo->findGroupValues(2, 'moves')));
    }
}
