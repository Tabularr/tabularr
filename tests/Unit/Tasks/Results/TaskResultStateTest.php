<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Results;

use App\Core\Database\SqliteConnection;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Results\TaskResultState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins how a listed file and its job_files row become the state the Result column names. */
final class TaskResultStateTest extends TestCase
{
    #[DataProvider('listedFiles')]
    public function testTheStateOutranksTheMatch(JobFileState $state, bool $kept, ?bool $matched, bool $recorded, TaskResultState $expected): void
    {
        self::assertSame($expected, TaskResultState::fromListed($state, $kept, $matched, $recorded));
    }

    /** @return iterable<string, array{JobFileState, bool, bool|null, bool, TaskResultState}> */
    public static function listedFiles(): iterable
    {
        yield 'a match' => [JobFileState::Changed, true, true, true, TaskResultState::Match];
        yield 'a context row' => [JobFileState::Unchanged, true, false, true, TaskResultState::Related];
        yield 'checked and passed with a row' => [JobFileState::Unchanged, true, false, false, TaskResultState::NotMatch];
        yield 'checked and passed without a row' => [JobFileState::Unchanged, false, null, false, TaskResultState::NotMatch];
        yield 'from before the matched field' => [JobFileState::Unchanged, true, null, true, TaskResultState::NotRecorded];
        yield 'skipped with a stale match' => [JobFileState::Skipped, true, true, false, TaskResultState::Skipped];
        yield 'skipped without a row' => [JobFileState::Skipped, false, null, false, TaskResultState::Skipped];
        yield 'failed' => [JobFileState::Failed, true, null, false, TaskResultState::Failed];
        yield 'still queued' => [JobFileState::Queued, false, null, false, TaskResultState::NotChecked];
        yield 'in flight' => [JobFileState::Processing, false, null, false, TaskResultState::NotChecked];
        yield 'a staged match' => [JobFileState::Staged, true, true, false, TaskResultState::Match];
    }

    #[DataProvider('listedFiles')]
    public function testTheStoredSqlReadsTheStateFromListedReads(JobFileState $state, bool $kept, ?bool $matched, bool $recorded, TaskResultState $expected): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE job_listed_files (state INTEGER, job_file_id INTEGER)');
        $db->exec('CREATE TABLE job_files (id INTEGER PRIMARY KEY, matched INTEGER, data_group_id INTEGER, data_json TEXT)');
        if ($kept) {
            $stmt = $db->prepare('INSERT INTO job_files VALUES (1, :matched, NULL, :data)');
            self::assertNotFalse($stmt);
            $stmt->bindValue(':matched', $matched === null ? null : (int) $matched, $matched === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $stmt->bindValue(':data', $recorded ? '{"size":1}' : null, $recorded ? SQLITE3_TEXT : SQLITE3_NULL);
            $stmt->execute();
        }
        $db->exec('INSERT INTO job_listed_files VALUES (' . $state->value . ', ' . ($kept ? '1' : 'NULL') . ')');

        self::assertSame($expected->value, $db->querySingle('SELECT ' . TaskResultState::storedSql('l', 'jf')
            . ' FROM job_listed_files l LEFT JOIN job_files jf ON jf.id = l.job_file_id'));
    }

    public function testAGroupLinkAloneMakesAContextRow(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec("CREATE TABLE job_listed_files (state INTEGER, job_file_id INTEGER); INSERT INTO job_listed_files VALUES (3, 1);
            CREATE TABLE job_files (id INTEGER PRIMARY KEY, matched INTEGER, data_group_id INTEGER, data_json TEXT);
            INSERT INTO job_files VALUES (1, 0, 7, NULL)");

        self::assertSame(TaskResultState::Related->value, $db->querySingle('SELECT ' . TaskResultState::storedSql('l', 'jf')
            . ' FROM job_listed_files l LEFT JOIN job_files jf ON jf.id = l.job_file_id'));
    }

    public function testTheResultColumnSortsMatchesFirstAndFilesOutsideTheRunLast(): void
    {
        $byRank = TaskResultState::cases();
        usort($byRank, static fn(TaskResultState $a, TaskResultState $b): int => $a->sortRank() <=> $b->sortRank());

        self::assertSame(
            [TaskResultState::Match, TaskResultState::Related, TaskResultState::NotMatch, TaskResultState::Skipped,
                TaskResultState::Failed, TaskResultState::NotRecorded, TaskResultState::NotChecked],
            $byRank,
        );
        self::assertCount(count(TaskResultState::cases()), array_unique(array_map(
            static fn(TaskResultState $state): int => $state->sortRank(),
            TaskResultState::cases(),
        )));
    }

    public function testEachStateReadsInTheTasksWordsOrAFixedWord(): void
    {
        $wording = TaskResultWording::forProfile(
            TaskResultProfile::Finder,
            resultWords: ['match' => 'Abnormal', 'related' => 'Season peer', 'not_match' => 'Normal'],
        );

        self::assertSame(
            ['Abnormal', 'Season peer', 'Normal', 'Skipped', 'Failed', 'Not checked', 'Not recorded'],
            array_map(static fn(TaskResultState $state): string => $state->label($wording), TaskResultState::cases()),
        );
    }
}
