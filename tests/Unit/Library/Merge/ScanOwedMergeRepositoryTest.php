<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use PHPUnit\Framework\TestCase;

/**
 * A scan's merge debt: recorded before its satellite writes, settled after its merge, and
 * abandoned only once its job has stopped running, because scans of different libraries
 * overlap and one must never repay or settle a debt another is still adding to.
 */
final class ScanOwedMergeRepositoryTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        foreach (CurrentSchema::owedWorkStatements() as $statement) {
            $this->db->exec($statement);
        }
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, status TEXT)');
        $this->db->exec("INSERT INTO jobs (id, status) VALUES (1, 'running'), (2, 'completed'), (3, 'failed'), (4, 'starting'), (5, 'canceled')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testADebtIsAbandonedOnlyOnceItsJobHasStoppedRunning(): void
    {
        $repository = $this->repository();
        foreach ([1, 2, 3, 4, 5] as $jobId) {
            self::assertTrue($repository->record($jobId)->isSuccess());
        }

        self::assertSame([2, 3, 5], array_keys($repository->findAbandoned(99)->getValue()));
    }

    public function testTheAskingScanNeverFindsItsOwnDebt(): void
    {
        $repository = $this->repository();
        self::assertTrue($repository->record(2)->isSuccess());
        self::assertTrue($repository->record(3)->isSuccess());

        self::assertSame([3], array_keys($repository->findAbandoned(2)->getValue()));
    }

    public function testADebtWhoseJobRowIsGoneOrWhichHadNoJobIsAbandoned(): void
    {
        $repository = $this->repository();
        self::assertTrue($repository->record(0)->isSuccess());
        self::assertTrue($repository->record(404)->isSuccess());

        self::assertSame([0, 404], array_keys($repository->findAbandoned(99)->getValue()));
    }

    /** A hand-run scan has no job, and a debt an upgrade left under 0 is not its own. */
    public function testAScanWithNoJobFindsTheDebtLeftBeforeIt(): void
    {
        $repository = $this->repository();
        self::assertTrue($repository->record(0)->isSuccess());

        self::assertSame([0], array_keys($repository->findAbandoned(0)->getValue()));
    }

    public function testRecordingTwiceKeepsOneRowAndSettlingRemovesOnlyTheNamedDebts(): void
    {
        $repository = $this->repository();
        self::assertTrue($repository->record(2)->isSuccess());
        self::assertTrue($repository->record(2)->isSuccess());
        self::assertTrue($repository->record(3)->isSuccess());

        self::assertSame(1, $repository->settle([], 2)->getValue());
        self::assertSame([3], array_keys($repository->findAbandoned(99)->getValue()));
        self::assertSame(0, $repository->settle([], 2)->getValue());
    }

    /** A library path's choices can move while a merge runs, after it passed the path's titles. */
    public function testADebtRecordedAgainDuringAMergeOutlivesThatMerge(): void
    {
        $repository = $this->repository();
        self::assertTrue($repository->record(0)->isSuccess());
        $read = $repository->findAbandoned(7)->getValue();
        self::assertSame([0 => 1], $read, 'The read names the write of each debt.');

        self::assertTrue($repository->record(0)->isSuccess());
        self::assertSame(0, $repository->settle($read)->getValue());
        self::assertSame(1, $repository->settle($repository->findAbandoned(7)->getValue())->getValue());
    }

    /** A hand-run scan records its own debt over the one left under 0, and its merge pays both. */
    public function testAScanWithNoJobSettlesTheDebtItRecordedOverAnother(): void
    {
        $repository = $this->repository();
        self::assertTrue($repository->record(0)->isSuccess());
        $read = $repository->findAbandoned(0)->getValue();
        self::assertTrue($repository->record(0)->isSuccess());

        self::assertSame(1, $repository->settle($read, 0)->getValue());
    }

    private function repository(): ScanOwedMergeRepository
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new ScanOwedMergeRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), new OwedWorkLedger($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()));
    }

    /** A negative job id shares the debt of a scan with no job, which such a scan finds too. */
    public function testNegativeJobIdsUseTheUnownedDebt(): void
    {
        $repository = $this->repository();
        self::assertTrue($repository->record(-5)->isSuccess());
        self::assertTrue($repository->record(2)->isSuccess());
        $found = $repository->findAbandoned(-5);
        self::assertTrue($found->isSuccess());
        self::assertSame([0, 2], array_keys($found->getValue()));

        $settled = $repository->settle($found->getValue(), -1);
        self::assertTrue($settled->isSuccess());
        self::assertSame(2, $settled->getValue());
        $remaining = $repository->findAbandoned(99);
        self::assertTrue($remaining->isSuccess());
        self::assertSame([], $remaining->getValue());
    }

    /** Settlement reports all removed debts while retaining unnamed debts. */
    public function testSettlingSeveralDebtsAddsTheirCounts(): void
    {
        $repository = $this->repository();
        foreach ([2, 3, 5] as $jobId) {
            self::assertTrue($repository->record($jobId)->isSuccess());
        }

        $settled = $repository->settle(array_diff_key($repository->findAbandoned(99)->getValue(), [5 => 0]));
        self::assertTrue($settled->isSuccess());
        self::assertSame(2, $settled->getValue());
        $remaining = $repository->findAbandoned(99);
        self::assertTrue($remaining->isSuccess());
        self::assertSame([5], array_keys($remaining->getValue()));
    }

    /** A missing ledger produces database failures for reads and settlement. */
    public function testQueryAndDeleteFailuresRemainDatabaseFailures(): void
    {
        $repository = $this->repository();
        self::assertTrue($this->db->exec('DROP TABLE scan_owed_work_items'));

        self::assertTrue($repository->findAbandoned(99)->isDatabaseFailure());
        self::assertTrue($repository->settle([], 2)->isDatabaseFailure());
    }

}
