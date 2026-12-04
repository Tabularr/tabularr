<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\TrackEdit\TrackRevertRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * One record per edited version: a newer edit replaces it, a write-back or a later version of
 * the output spends it, and a purge deletes the records naming its files on either side.
 */
final class TrackRevertRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private TrackRevertRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->enableExceptions(true);
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $this->db->exec(CurrentSchema::taskTrackRevertsDdl());
        $this->db->exec("INSERT INTO media_files VALUES (1, '2026-01-01'), (2, '2026-01-02'), (3, NULL), (4, '2026-01-01'), (5, '2026-01-02'), (6, '2026-01-01'), (7, NULL)");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->repository = new TrackRevertRepository($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testANewerEditOfTheSameVersionReplacesTheRecord(): void
    {
        self::assertSucceeded($this->repository->record(1, 2, 10, '{"older":1}', '2026-01-01 00:00:00'));
        self::assertSucceeded($this->repository->record(1, 3, 11, '{"newer":1}', '2026-01-02 00:00:00'));

        self::assertSame(['output_media_file_id' => 3, 'revert_json' => '{"newer":1}'], $this->repository->find(1)->getValue());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM task_track_reverts'));
        self::assertNull($this->repository->find(9)->getValue());
        self::assertSame(1, $this->repository->delete(1)->getValue());
        self::assertNull($this->repository->find(1)->getValue());
    }

    /** A record whose output is no longer the live version is spent, and one whose output is live stays. */
    public function testOnlyRecordsWithALiveOutputSurvive(): void
    {
        self::assertSucceeded($this->repository->record(1, 3, 10, '{}', '2026-01-01 00:00:00'));
        self::assertSucceeded($this->repository->record(4, 5, 10, '{}', '2026-01-01 00:00:00'));

        self::assertSame(1, $this->repository->deleteSpent()->getValue());
        self::assertSame('[1]', $this->db->querySingle('SELECT json_group_array(media_file_id) FROM task_track_reverts'));
    }

    /** A purge removes every record that names one of its files, as the edited version or as its output. */
    public function testAPurgeDeletesRecordsOnEitherSide(): void
    {
        self::assertSucceeded($this->repository->record(1, 3, 10, '{}', '2026-01-01 00:00:00'));
        self::assertSucceeded($this->repository->record(4, 5, 10, '{}', '2026-01-01 00:00:00'));
        self::assertSucceeded($this->repository->record(6, 7, 10, '{}', '2026-01-01 00:00:00'));

        self::assertSame(2, $this->repository->deleteForFiles([...range(100, 1000), 3, 4])->getValue());
        self::assertSame('[6]', $this->db->querySingle('SELECT json_group_array(media_file_id) FROM task_track_reverts'));
        self::assertSame(0, $this->repository->deleteForFiles([])->getValue());
    }
}
