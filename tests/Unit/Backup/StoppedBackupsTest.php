<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\BackupRunLock;
use App\Backup\BackupWorkingFolder;
use App\Backup\StoppedBackups;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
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
                status TEXT NOT NULL DEFAULT 'created', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)",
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

    public function testTheBackgroundRunnerSettlesWithTheCheckAtItsStart(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/bin/background-runner.php');

        self::assertStringContainsString('$stoppedBackups->settle()->log(', $source);
    }

    private function settle(): StoppedBackups
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        $logger = self::createStub(LoggerInterface::class);

        return new StoppedBackups($main, new SqliteRunnerFactory(), BackupRunLock::in($this->root . '/runtime'), $logger, new SqliteIntegrityCheck(new SqliteRunnerFactory(), $logger));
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

    private function row(string $name, string $path): void
    {
        $insert = $this->db->prepare("INSERT INTO system_backups (backup_name, backup_path, status) VALUES (:name, :path, 'creating')");
        self::assertNotFalse($insert);
        $insert->bindValue(':name', $name, SQLITE3_TEXT);
        $insert->bindValue(':path', $path, SQLITE3_TEXT);
        $insert->execute();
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
