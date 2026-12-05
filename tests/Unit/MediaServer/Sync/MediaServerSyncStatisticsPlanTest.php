<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaServer\Sync\MediaServerSyncStatistics;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A new install's database has no planner statistics, and a media server connected after the
 * first library scan fills `mediaserver_entries` through its owed reads or a recent-changes sync,
 * outside any scan. Such a sync refreshes the statistics of the tables it grew, so the table has
 * them before the night's maintenance, and the read of one episode's media server row keeps the
 * index of the episode on the statistics the sync's rows give.
 *
 * Without statistics, a read that names the server's service as a plain column takes the index of
 * the date added, which leads with the service and reads about a third of the table, so the
 * last assertion shows the statistics are the sync's and are in force.
 */
final class MediaServerSyncStatisticsPlanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The episodes each of the three media servers holds, as a library of a few hundred episodes gives. */
    private const int EPISODES = 600;

    private string $tmpDir;

    private MainDatabase $mainDatabase;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tmpDir = $this->createTemporaryDirectory('sync-statistics-plan');
        $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $this->config(), $this->silentLogger());
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase,
            $this->silentLogger(),
            new RuntimeDatabase($this->silentLogger(), $this->tmpDir),
            new CacheSchema($this->silentLogger()),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
        $this->db = $this->mainDatabase->getDb();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testASyncOutsideAScanGivesTheMediaServerTablesStatisticsAndTheEpisodeReadKeepsItsIndex(): void
    {
        self::assertSame(0, $this->statisticsOf('mediaserver_entries'), 'a new database has no statistics of the table');
        $stats = $this->writeWhatASyncWrites();

        (new MediaServerSyncStatistics(
            new PlannerStatisticsRefresher($this->mainDatabase, new SqliteRunnerFactory(), $this->silentLogger(), new ResultHandler($this->silentLogger())),
            new ResultHandler($this->silentLogger()),
        ))->afterSync([$stats]);

        self::assertGreaterThan(0, $this->statisticsOf('mediaserver_entries'), 'the sync analyzed the table it grew');
        foreach (MediaServerService::cases() as $service) {
            $plan = $this->plan('SELECT ' . MediaServerWinningRow::subRowWinningIdSubquery(
                'mediaserver_entries',
                'p.media_entry_id = 7' . MediaServerWinningRow::servicePredicate('p', $service),
            ));
            self::assertMatchesRegularExpression('/SEARCH p USING (COVERING )?INDEX idx_mediaserver_entries_media_entry \(media_entry_id=\?/', $plan, $service->value . ': ' . $plan);
        }
        $plain = $this->plan("SELECT id FROM mediaserver_entries WHERE service = 'plex' AND media_entry_id = 7");
        self::assertStringContainsString('idx_mediaserver_entries_media_entry (media_entry_id=?)', $plain, 'the statistics steer even a read that names the service plainly: ' . $plain);
    }

    /**
     * The rows three media servers' syncs write for the same episodes: one row per server and
     * episode, each server with its own connection and added dates, and the stats that count them.
     */
    private function writeWhatASyncWrites(): MediaServerSyncStats
    {
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = OFF'));
        self::assertTrue($this->db->exec('BEGIN'));
        $stats = new MediaServerSyncStats();
        $insert = $this->db->prepare("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, remote_added_at, created_at, updated_at)
            VALUES (:entry, :connection, :service, '1', :remote, :added, '2026-12-05 10:00:00', '2026-12-05 10:00:00')");
        self::assertNotFalse($insert);
        foreach (MediaServerService::cases() as $index => $service) {
            for ($entry = 1; $entry <= self::EPISODES; $entry++) {
                $insert->bindValue(':entry', $entry, SQLITE3_INTEGER);
                $insert->bindValue(':connection', $index + 1, SQLITE3_INTEGER);
                $insert->bindValue(':service', $service->value, SQLITE3_TEXT);
                $insert->bindValue(':remote', (string) ($entry * 10 + $index), SQLITE3_TEXT);
                $insert->bindValue(':added', sprintf('2026-%02d-%02d 12:00:00', 1 + $entry % 12, 1 + $entry % 28), SQLITE3_TEXT);
                self::assertNotFalse($insert->execute());
                $insert->reset();
                $stats->incrementMembers();
            }
        }
        self::assertTrue($this->db->exec('COMMIT'));

        return $stats;
    }

    /** How many `sqlite_stat1` rows record the table, which is none before its first ANALYZE. */
    private function statisticsOf(string $table): int
    {
        $present = $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'sqlite_stat1'");

        return $present === 0 ? 0 : Cast::toInt($this->db->querySingle("SELECT COUNT(*) FROM sqlite_stat1 WHERE tbl = '{$table}'"));
    }

    private function plan(string $sql): string
    {
        $result = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $details = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $details[] = Cast::toString($row['detail'] ?? '');
        }

        return implode(' | ', $details);
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tmpDir);

        return $config;
    }

    private function silentLogger(): LoggerInterface
    {
        return self::createStub(LoggerInterface::class);
    }
}
