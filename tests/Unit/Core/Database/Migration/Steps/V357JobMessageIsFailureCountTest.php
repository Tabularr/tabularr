<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V357JobMessageIsFailureCount;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V357JobMessageIsFailureCount.php
 *
 * A run stored before the update says whether its message is the failure count sentence by the
 * same three wordings the Task Dashboard read before, so it shows the same leading reason after the
 * update as it did before, and the step reads the runs a few at a time.
 */
final class V357JobMessageIsFailureCountTest extends TestCase
{
    private SqliteConnection $db;
    private SchemaDdlOperations $ddl;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
        (new CurrentSchema($main, $this->ddl))->create();
        // The database as version 356 left it.
        self::assertTrue($this->db->exec('ALTER TABLE jobs DROP COLUMN message_is_failure_count'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Each wording a stored run may hold, and whether the Task Dashboard took it as the count sentence. */
    #[DataProvider('storedMessages')]
    public function testAStoredRunReadsAsTheDashboardReadItBefore(?string $message, bool $expected): void
    {
        $this->job(1, 'completed_with_errors', $message);

        $this->migrate(100);

        self::assertSame($expected ? 1 : 0, Cast::toInt($this->db->querySingle('SELECT message_is_failure_count FROM jobs WHERE id = 1')));
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function storedMessages(): iterable
    {
        yield 'one file' => ['1 file failed (0 checked of 1).', true];
        yield 'many files' => ['1,234 of 1,241 files failed, 5 were checked, and 2 were skipped.', true];
        yield 'one clause' => ['12 of 1,200 files failed and 1,188 were checked.', true];
        yield 'every file' => ['1 of 1 file failed.', true];
        yield 'with a closing note' => ['1 of 1 file failed. Shorten the name of the folder "Show" by at least 5 characters.', false];
        yield 'a reason that only starts like it' => ['1 of 3 files failed to move because the disk is full.', false];
        yield 'wording before it counted the total' => ['1,234 files failed (5 checked, 2 skipped of 1,241).', true];
        yield 'a safety policy whose name has a dot' => ['1 of 3 files failed, 1 was checked, 1 changed, and 1 was protected by "Keep v2.0 files".', true];
        yield 'a title run that names its rows' => ['4 of 961 series and movies failed and 957 were left unchanged.', true];
        yield 'old wording' => ['Finished with 1 error(s) (0 checked of 1).', true];
        yield 'old wording, many' => ['Finished with 12 error(s) (0 checked of 12).', true];
        yield 'surrounding space' => ["  Finished with 1 error(s) (0 checked of 1).\n", true];
        yield 'a real reason' => ['Command timed out after 10s: mediainfo', false];
        yield 'a reason naming a count' => ['2 files failed to move because the disk is full.', false];
        yield 'a sentence that only starts like it' => ['Finished with 1 error(s) (0 checked of 1). The disk is full.', false];
        yield 'empty' => ['', false];
        yield 'null' => [null, false];
    }

    /** Only a run that ended in an error is read, because no other run shows a failure reason. */
    public function testOnlyRunsThatEndedInAnErrorAreMarked(): void
    {
        $this->job(1, 'failed', '1 of 1 file failed.');
        $this->job(2, 'completed', '1 of 1 file failed.');
        $this->job(3, 'canceled', '1 of 1 file failed.');

        $this->migrate(100);

        self::assertSame([[1, 1], [2, 0], [3, 0]], $this->marks());
    }

    /** Runs are read a few at a time, so every run past the first batch is read too, and a second run of the step changes nothing. */
    public function testTheRunsAreReadInBatchesAndEveryOneIsMarked(): void
    {
        foreach (range(1, 7) as $id) {
            $this->job($id, $id === 4 ? 'failed' : 'completed_with_errors', $id % 2 === 1 ? $id . ' of 9 files failed.' : 'The disk is full.');
        }

        $this->migrate(2);
        $this->migrate(2);

        self::assertSame([[1, 1], [2, 0], [3, 1], [4, 0], [5, 1], [6, 0], [7, 1]], $this->marks());
    }

    private function migrate(int $batch): void
    {
        self::assertTrue((new V357JobMessageIsFailureCount($batch))->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class))->isSuccess());
    }

    private function job(int $id, string $status, ?string $message): void
    {
        $insert = $this->db->prepare("INSERT INTO jobs (id, task_key, status, error_message) VALUES (:id, 'remux', :status, :message)");
        self::assertNotFalse($insert);
        $insert->bindValue(':id', $id, SQLITE3_INTEGER);
        $insert->bindValue(':status', $status, SQLITE3_TEXT);
        $insert->bindValue(':message', $message, $message === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($insert->execute());
    }

    /** @return list<array{int, int}> */
    private function marks(): array
    {
        $rows = [];
        $result = $this->db->query('SELECT id, message_is_failure_count FROM jobs ORDER BY id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [Cast::toInt($row[0]), Cast::toInt($row[1])];
        }

        return $rows;
    }
}
