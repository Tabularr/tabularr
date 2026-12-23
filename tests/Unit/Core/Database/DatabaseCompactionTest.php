<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\SettingsRegistry;
use App\Core\Background\WorkPause;
use App\Core\Database\DatabaseCompaction;
use App\Core\Database\SqliteBusyRetry;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A process that compacts is seen by every other process and never by itself, and its end, a kill
 * included, ends every wait. The other process is a real one, because `flock()` and a kill are what
 * is tested.
 */
final class DatabaseCompactionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('compaction');
    }

    public function testNobodyWaitsWithoutACompactionAndTheCompactorNeverWaitsForItself(): void
    {
        $compaction = new DatabaseCompaction($this->folder . '/runtime/compaction.lock');
        self::assertFalse($compaction->isUnderWay());
        self::assertFalse($compaction->endedWithin(60));

        self::assertSame('done', $compaction->run(static function () use ($compaction): string {
            self::assertFalse($compaction->isUnderWay());

            return 'done';
        }));

        self::assertFalse($compaction->isUnderWay());
        self::assertTrue($compaction->endedWithin(60));
    }

    public function testAnotherProcessIsWaitedForUntilItIsKilled(): void
    {
        $lock = $this->folder . '/compaction.lock';
        $compaction = new DatabaseCompaction($lock);
        $holder = $this->hold($lock, 60);
        self::assertTrue($compaction->isUnderWay());
        touch($lock, time() - 60);
        self::assertFalse($compaction->waitWhileYoungerThan(10), 'a web request does not wait for a compaction that is no longer young');
        self::assertFalse(SqliteBusyRetry::waitsForCompaction($compaction, 'frankenphp'), 'a web request never waits in the shared layer');

        proc_terminate($holder, 9);
        proc_close($holder);

        self::assertTrue($compaction->waitUntilOver());
    }

    /** A web request waits for a compaction that has just begun, so a small database costs it no error. */
    public function testAWebRequestWaitsForAYoungCompaction(): void
    {
        $lock = $this->folder . '/compaction.lock';
        $holder = $this->hold($lock, 1);
        $pause = new WorkPause(new DatabaseCompaction($lock), sapi: 'frankenphp');

        self::assertTrue($pause->waitForCompaction());
        proc_close($holder);

        $holder = $this->hold($lock, 60);
        touch($lock, time() - SettingsRegistry::WEB_COMPACTION_WAIT_SECONDS - 1);
        self::assertFalse($pause->waitForCompaction());
        proc_terminate($holder, 9);
        proc_close($holder);
    }

    /**
     * A write that meets a compaction goes through once it ends, although the compaction outlasts
     * the busy timeout and every retry. Without the wait it fails with "database is locked".
     */
    public function testAWriteOutlastsACompactionLongerThanTheBusyTimeout(): void
    {
        $path = $this->folder . '/main.db';
        $db = new SqliteConnection($path);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE t (v INTEGER)');
        $db->busyTimeout(100);
        $holder = $this->hold($this->folder . '/compaction.lock', 2, $path);
        $statement = $db->prepare('INSERT INTO t VALUES (1)');
        self::assertNotFalse($statement);

        $written = false;
        $compaction = new DatabaseCompaction($this->folder . '/compaction.lock');
        for ($try = 0; $try < 3 && $written === false; $try++) {
            $written = $statement->execute();
            if ($written === false) {
                self::assertTrue(SqliteBusyRetry::isBusyOrLockedError($db->lastErrorCode(), $db->lastErrorMsg()));
                self::assertTrue(SqliteBusyRetry::waitsForCompaction($compaction, 'cli'));
            }
        }
        proc_close($holder);

        self::assertNotFalse($written);
        self::assertSame(1, $db->querySingle('SELECT count(*) FROM t'));
        $db->close();
    }

    /**
     * Starts a process that holds the lock, and the write lock of a database when one is named, for
     * `$seconds`, and returns once it holds them.
     *
     * @return resource
     */
    private function hold(string $lock, int $seconds, string $database = '')
    {
        $script = $this->folder . '/hold.php';
        file_put_contents($script, '<?php [, $lock, $seconds, $database] = $argv; $handle = fopen($lock, "c"); flock($handle, LOCK_EX);
            if ($database !== "") { $db = new SQLite3($database); $db->exec("BEGIN IMMEDIATE"); }
            echo "held\n"; sleep((int) $seconds); if ($database !== "") { $db->exec("COMMIT"); }');
        $process = proc_open([PHP_BINARY, $script, $lock, (string) $seconds, $database], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("held\n", fgets($pipes[1]));

        return $process;
    }
}
