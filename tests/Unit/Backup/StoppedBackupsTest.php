<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\BackupEnd;
use App\Backup\BackupRunLock;
use App\Backup\BackupWorkingFolder;
use App\Backup\StoppedBackups;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Scanner\Parallel\JobCancelRequests;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The start settles the rows a stopped backup left without reading a whole file through, and the
 * background runner's settle reads it.
 *
 * Measured on 2026-11-26 on a lab guest: the integrity check of a 3 GB backup at the web's start
 * held the first request for over a minute.
 */
final class StoppedBackupsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('stopped-backups');
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            "CREATE TABLE system_backups (id INTEGER PRIMARY KEY AUTOINCREMENT, backup_name TEXT NOT NULL,
                backup_path TEXT NOT NULL, backup_size_bytes INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'created', metadata_json TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStartLeavesAWholeFileForTheCheckAndSettlesTheRest(): void
    {
        $whole = $this->backupFile('whole.db');
        $half = $this->backupFile('half.db');
        $bytes = (string) file_get_contents($half);
        file_put_contents($half, substr($bytes, 0, intdiv(strlen($bytes), 2)));
        $this->row('whole', $whole);
        $this->row('half', $half);
        $this->row('gone', $this->root . '/never-placed.db');

        $settled = $this->settle()->settle(checkFiles: false);

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertSame(2, $settled->getValue());
        self::assertSame(['gone' => 'stopped', 'half' => 'stopped', 'whole' => 'creating'], $this->statuses());

        $settled = $this->settle()->settle();

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertSame(1, $settled->getValue());
        self::assertSame('created', $this->statuses()['whole']);
    }

    /** The settle removes a stopped backup's run folder, and the working folder with it once nothing else is left. */
    public function testTheSettleRemovesTheWorkingFolderWithItsLastStoppedRun(): void
    {
        $working = $this->root . '/' . BackupWorkingFolder::NAME;
        mkdir($working . '/0123456789ab', 0777, true);
        file_put_contents($working . '/0123456789ab/stopped.db', 'half a copy');

        self::assertTrue($this->settle()->settle()->isSuccess());

        self::assertDirectoryDoesNotExist($working);
    }

    /** An empty working folder, as an earlier version left after every backup, goes at the next settle. */
    public function testTheSettleRemovesAnEmptyWorkingFolder(): void
    {
        $working = $this->root . '/' . BackupWorkingFolder::NAME;
        mkdir($working, 0777, true);

        self::assertTrue($this->settle()->settle()->isSuccess());

        self::assertDirectoryDoesNotExist($working);
    }

    /** A whole copy that waits for the backup folder keeps the working folder, because it is still needed. */
    public function testTheSettleKeepsTheWorkingFolderWhileACopyWaitsInIt(): void
    {
        $working = $this->root . '/' . BackupWorkingFolder::NAME;
        mkdir($working . '/0123456789ab', 0777, true);
        file_put_contents($working . '/0123456789ab/stopped.db', 'half a copy');
        file_put_contents($working . '/pre_restore.db', 'a whole copy a start left');

        self::assertTrue($this->settle()->settle()->isSuccess());

        self::assertDirectoryDoesNotExist($working . '/0123456789ab');
        self::assertFileExists($working . '/pre_restore.db');
    }

    /**
     * A stopped backup keeps its row for a day with the reason Backup History shows: a person
     * stopped it when its job has a cancel request, and Tabularr stopped it otherwise, as for a
     * restart, an update, or a backup no job ran.
     */
    public function testAStoppedBackupSaysWhetherAPersonOrTabularrStoppedIt(): void
    {
        $this->row('by-person', $this->root . '/never-placed-1.db', ['job_id' => 7]);
        $this->row('by-tabularr', $this->root . '/never-placed-2.db', ['job_id' => 8]);
        $this->row('no-job', $this->root . '/never-placed-3.db');

        self::assertTrue($this->settle(canceled: [7])->settle()->isSuccess());

        self::assertSame(['by-person' => 'stopped', 'by-tabularr' => 'stopped', 'no-job' => 'stopped'], $this->statuses());
        $reasons = $this->metadata(BackupEnd::REASON);
        self::assertSame(BackupEnd::BY_PERSON, $reasons['by-person']);
        self::assertSame(BackupEnd::BY_TABULARR, $reasons['by-tabularr']);
        self::assertSame(BackupEnd::BY_TABULARR, $reasons['no-job']);
        foreach ($this->metadata(BackupEnd::ENDED_AT) as $name => $endedAt) {
            self::assertIsString($endedAt, $name);
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $endedAt, $name);
        }
    }

    /**
     * A stopped or failed backup has no file, so its row goes a day after it ended, and a row
     * from before the time was kept goes a day after it was written. A finished backup stays.
     */
    public function testARowOfABackupThatEndedADayAgoIsRemoved(): void
    {
        $dayAgo = gmdate('Y-m-d H:i:s', time() - 86_400 - 60);
        $hourAgo = gmdate('Y-m-d H:i:s', time() - 3600);
        $this->row('stopped-yesterday', $this->root . '/a.db', [BackupEnd::ENDED_AT => $dayAgo], 'stopped');
        $this->row('failed-yesterday', $this->root . '/b.db', [BackupEnd::ENDED_AT => $dayAgo, BackupEnd::REASON => BackupEnd::DISK_FULL], 'failed');
        $this->row('stopped-old-row', $this->root . '/c.db', [], 'stopped', $dayAgo);
        $this->row('failed-an-hour-ago', $this->root . '/d.db', [BackupEnd::ENDED_AT => $hourAgo], 'failed', $dayAgo);
        $this->row('created-long-ago', $this->backupFile('e.db'), [], 'created', $dayAgo);

        self::assertTrue($this->settle()->settle()->isSuccess());

        self::assertSame(['created-long-ago' => 'created', 'failed-an-hour-ago' => 'failed'], $this->statuses());
    }

    public function testTheBackgroundRunnerSettlesWithTheCheckAtItsStart(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/bin/background-runner.php');

        self::assertStringContainsString('$stoppedBackups->settle()->log(', $source);
    }

    /** @param list<int> $canceled The jobs a person asked to stop. */
    private function settle(array $canceled = []): StoppedBackups
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        $logger = self::createStub(LoggerInterface::class);

        $jobs = self::createStub(JobCancelRequests::class);
        $jobs->method('isCancelRequested')->willReturnCallback(static fn(int $jobId): Result => Result::successWithBool(in_array($jobId, $canceled, true)));

        return new StoppedBackups($main, new SqliteRunnerFactory(), BackupRunLock::in($this->root . '/runtime'), $logger, new SqliteIntegrityCheck(new SqliteRunnerFactory(), $logger), $jobs);
    }

    private function backupFile(string $name): string
    {
        $path = $this->root . '/' . $name;
        $file = new SqliteConnection($path);
        $file->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT)');
        $file->exec("INSERT INTO media_files (file_path) VALUES ('/media/a.mkv'), ('/media/b.mkv')");
        $file->close();

        return $path;
    }

    /** @param array<string, mixed> $metadata */
    private function row(string $name, string $path, array $metadata = [], string $status = 'creating', ?string $createdAt = null): void
    {
        $insert = $this->db->prepare(
            'INSERT INTO system_backups (backup_name, backup_path, status, metadata_json, created_at)
             VALUES (:name, :path, :status, :metadata, :created)',
        );
        self::assertNotFalse($insert);
        $insert->bindValue(':name', $name, SQLITE3_TEXT);
        $insert->bindValue(':path', $path, SQLITE3_TEXT);
        $insert->bindValue(':status', $status, SQLITE3_TEXT);
        $insert->bindValue(':metadata', (string) json_encode((object) $metadata), SQLITE3_TEXT);
        $insert->bindValue(':created', $createdAt ?? gmdate('Y-m-d H:i:s'), SQLITE3_TEXT);
        $insert->execute();
    }

    /** @return array<string, mixed> One metadata key of every row, by the row's name. */
    private function metadata(string $key): array
    {
        $values = [];
        $query = $this->db->query('SELECT backup_name, metadata_json FROM system_backups ORDER BY backup_name');
        self::assertNotFalse($query);
        while ($row = $query->fetchArray(SQLITE3_ASSOC)) {
            $decoded = json_decode(Cast::toString($row['metadata_json'] ?? ''), true);
            $values[Cast::toString($row['backup_name'] ?? '')] = is_array($decoded) ? ($decoded[$key] ?? null) : null;
        }

        return $values;
    }

    /** @return array<string, string> */
    private function statuses(): array
    {
        $statuses = [];
        $query = $this->db->query('SELECT backup_name, status FROM system_backups ORDER BY backup_name');
        self::assertNotFalse($query);
        while ($row = $query->fetchArray(SQLITE3_ASSOC)) {
            $statuses[Cast::toString($row['backup_name'] ?? '')] = Cast::toString($row['status'] ?? '');
        }

        return $statuses;
    }
}
