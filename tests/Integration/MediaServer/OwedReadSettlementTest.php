<?php

declare(strict_types=1);

namespace Tests\Integration\MediaServer;

use App\Core\Database\SqliteRunnerFactory;
use App\Library\Owed\OwedWorkLedger;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\RuntimeOwedWorkViews;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/**
 * A media server read that one settlement postponed sees what changed in the library before the
 * next settlement checks it again, on a database the migrations built.
 */
final class OwedReadSettlementTest extends TestCase
{
    use AssertsResults;
    use CreatesMigratedJobDatabase;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        RuntimeOwedWorkViews::create($this->db);
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex', 'Plex', 'plex')"));
        self::assertTrue($this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (10, '/one.mkv', 'one.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP),
                (11, '/two.mkv', 'two.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP),
                (12, '/three.mkv', 'three.mkv', 'mkv', 10, 1, CURRENT_TIMESTAMP)"));
        self::assertTrue($this->db->exec("INSERT INTO owed_media_server_reads
            (connection_id, media_file_id, title_path, owed_at, next_read_at)
            VALUES (1, 10, '/title', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (1, 11, '/title', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (1, 12, '/title', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"));
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** A change to the library after one settlement is observed when the postponed row is checked again. */
    #[DataProvider('settlementChanges')]
    public function testNextSettlementObservesAChangeAfterThePostponement(string $change): void
    {
        $factory = new SqliteRunnerFactory();
        $repository = new MediaServerOwedReadRepository($this->library, $factory, $this->logger, new OwedWorkLedger($this->library, $this->logger, $factory));

        $first = self::assertSucceeded($repository->settle($this->pendingRows(), [1 => true], [1 => '2099-01-01 00:00:00']));
        self::assertSame(3, $first['waiting']);
        self::assertTrue($this->db->exec($change));
        $row = $this->pendingRows()[0];
        $row['reads'] = 1;
        $outcome = self::assertSucceeded($repository->settle([$row], [1 => true], [2 => '2099-01-02 00:00:00']));
        self::assertSame(['listed' => 1, 'dropped' => 0, 'waiting' => 0, 'spent' => [], 'unread' => []], $outcome);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE media_file_id = 10'));
        self::assertSame(2, $this->db->querySingle("SELECT COUNT(*) FROM owed_media_server_reads WHERE reads = 1 AND next_read_at = '2099-01-01 00:00:00'"));
    }

    /** @return array<string, array{string}> */
    public static function settlementChanges(): array
    {
        return [
            'file removed' => ['UPDATE media_files SET deleted_at = CURRENT_TIMESTAMP WHERE id = 10'],
            'file listed' => ["INSERT INTO mediaserver_files (connection_id, media_file_id, service, created_at, updated_at)
                VALUES (1, 10, 'plex', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"],
        ];
    }

    /** @return list<array{connection_id: int, media_file_id: int, title_path: string, reads: int, app_change: bool, owed_at: string}> */
    private function pendingRows(): array
    {
        return array_map(static fn(int $id): array => ['connection_id' => 1, 'media_file_id' => $id, 'title_path' => '/title', 'reads' => 0, 'app_change' => false, 'owed_at' => '2026-11-15 00:00:00'], [10, 11, 12]);
    }
}
