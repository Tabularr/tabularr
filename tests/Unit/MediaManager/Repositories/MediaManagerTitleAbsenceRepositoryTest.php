<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Unmatched probes preserve positive title ids and refresh their observation time. */
final class MediaManagerTitleAbsenceRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private MediaManagerTitleAbsenceRepository $repository;

    /** Each test receives an isolated unmatched-probe table. */
    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE mediamanager_title_absences (media_title_id INTEGER PRIMARY KEY, probed_at TEXT NOT NULL, held_by_media_title_id INTEGER)');
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $this->repository = new MediaManagerTitleAbsenceRepository($database, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    protected function tearDown(): void
    {
        $this->db->setAuthorizer(null);
        $this->db->close();
    }

    /**
     * Probe records discard invalid ids, and a title probed again with the same answer keeps its
     * row as it is, so a media manager pass over titles it still does not hold writes no row, and
     * `probed_at` says since when the answer has held.
     */
    public function testRecordsDistinctPositiveIdsAndKeepsAnUnchangedProbe(): void
    {
        self::assertSucceeded($this->repository->recordUnmatched([0, -1, 1, 1, 2], '2026-10-10 10:00:00'));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM mediamanager_title_absences'));
        self::assertFalse($this->repository->hasAbsence(0));
        self::assertFalse($this->repository->hasAbsence(-1));
        self::assertTrue($this->repository->hasAbsence(1));
        self::assertTrue($this->repository->hasAbsence(2));
        self::assertFalse($this->repository->hasAbsence(3));
        $before = (int) $this->db->querySingle('SELECT total_changes()');
        self::assertSucceeded($this->repository->recordUnmatched([1], '2026-10-10 11:00:00'));
        self::assertSame($before, (int) $this->db->querySingle('SELECT total_changes()'), 'The same answer again writes no row.');
        self::assertSame('2026-10-10 10:00:00', $this->db->querySingle('SELECT probed_at FROM mediamanager_title_absences WHERE media_title_id = 1'));
        self::assertSame('2026-10-10 10:00:00', $this->db->querySingle('SELECT probed_at FROM mediamanager_title_absences WHERE media_title_id = 2'));
    }

    /** A held title names its holder, and a later no match clears the holder again. */
    public function testHeldElsewhereNamesTheHolderUntilANoMatchReplacesIt(): void
    {
        self::assertSucceeded($this->repository->recordHeldElsewhere([200 => 100, 0 => 100, 300 => 0, 400 => 400], '2026-11-17 10:00:00'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM mediamanager_title_absences'));
        self::assertTrue($this->repository->hasAbsence(200));
        self::assertSame(100, $this->db->querySingle('SELECT held_by_media_title_id FROM mediamanager_title_absences WHERE media_title_id = 200'));

        self::assertSucceeded($this->repository->recordUnmatched([200], '2026-11-17 11:00:00'));
        self::assertNull($this->db->querySingle('SELECT held_by_media_title_id FROM mediamanager_title_absences WHERE media_title_id = 200'));

        self::assertSucceeded($this->repository->recordHeldElsewhere([200 => 150], '2026-11-17 12:00:00'));
        self::assertSame(
            ['probed_at' => '2026-11-17 12:00:00', 'held_by_media_title_id' => 150],
            $this->db->querySingle('SELECT probed_at, held_by_media_title_id FROM mediamanager_title_absences WHERE media_title_id = 200', true),
        );

        $before = (int) $this->db->querySingle('SELECT total_changes()');
        self::assertSucceeded($this->repository->recordHeldElsewhere([200 => 150], '2026-11-17 13:00:00'));
        self::assertSame($before, (int) $this->db->querySingle('SELECT total_changes()'), 'The same holder again writes no row.');
        self::assertSame('2026-11-17 12:00:00', $this->db->querySingle('SELECT probed_at FROM mediamanager_title_absences WHERE media_title_id = 200'));
    }

    /** Forgetting spans multiple chunks and preserves titles outside the requested ids. */
    public function testForgetsAcrossTheChunkBoundaryAndRetainsUnlistedProbes(): void
    {
        self::assertSucceeded($this->repository->recordUnmatched(range(1, 902), '2026-10-10 10:00:00'));
        self::assertSucceeded($this->repository->forget([0, -1, 1, ...range(1, 901)]));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM mediamanager_title_absences'));
        self::assertTrue($this->repository->hasAbsence(902));
        self::assertFalse($this->repository->hasAbsence(901));
    }

    /** Empty and invalid batches succeed without accessing a database table. */
    public function testEmptyAndInvalidBatchesDoNotAccessTheTable(): void
    {
        $this->db->exec('DROP TABLE mediamanager_title_absences');
        self::assertSucceeded($this->repository->recordUnmatched([], 'unused'));
        self::assertSucceeded($this->repository->recordUnmatched([0, -1], 'unused'));
        self::assertSucceeded($this->repository->forget([]));
        self::assertSucceeded($this->repository->forget([0, -1]));
        self::assertFalse($this->repository->hasAbsence(0));
    }

    /** Database refusals remain failures and cannot report a present probe. */
    public function testDatabaseRefusalsPreserveTheFailureSubtype(): void
    {
        $this->db->setAuthorizer(static fn(int $code): int => $code === \SQLite3::INSERT || $code === \SQLite3::DELETE || $code === \SQLite3::READ ? \SQLite3::DENY : \SQLite3::OK);
        foreach ([$this->repository->recordUnmatched([1], 'unused'), $this->repository->forget([1])] as $result) {
            self::assertTrue($result->isFailure());
            self::assertSame('database_failure', $result->getSubtype()?->value);
        }
        self::assertFalse($this->repository->hasAbsence(1));
    }
}
