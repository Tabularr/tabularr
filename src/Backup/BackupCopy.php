<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\SettingsRegistry;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Process\PhpCliCommand;

/**
 * Copies the database for a backup in a child process, so the run can say how far the copy is.
 *
 * `VACUUM INTO` is one statement that returns only when the copy is whole, three to five minutes
 * on a library of more than 500,000 files, and PHP's SQLite has no progress callback. The child runs the
 * statement, and the parent reads the size of the copy in the working folder against the
 * database's size twice a second and hands both to the caller. The child reads the database
 * through its own connection, which sees what the parent's connection committed, the backup's
 * own row included.
 *
 * A child that cannot start, such as on a host whose PHP the app cannot name, asks the caller to
 * copy in its own process instead, as every backup did before, by answering null. The child's
 * first line, `ready`, is written before it opens the database, so a child that ends without it
 * never started and one that ends after it failed with the reason it wrote.
 */
final readonly class BackupCopy
{
    /** The child, which runs {@see vacuumInto()}. */
    public const string SCRIPT = __DIR__ . '/../../bin/backup-copy.php';

    /** How often the parent reads the size of the copy, in microseconds. */
    private const int POLL_MICROSECONDS = 500_000;

    /**
     * @param non-empty-list<string>|null $phpPrefix The PHP CLI, or null for {@see PhpCliCommand::prefix()},
     *                                                which is asked only when a copy starts, because
     *                                                it can ask the system which program runs.
     * @param string $script The child, {@see SCRIPT} outside a test.
     */
    public function __construct(private ?array $phpPrefix = null, private string $script = self::SCRIPT) {}

    /**
     * Copies the database at `$source` into the empty file `$target`, and calls `$onProgress` with
     * the bytes copied and the database's size while the copy runs and once when it ends.
     *
     * @param \Closure(int, int): void $onProgress
     * @return Result<null>|null The copy's outcome, or null when the child could not start, so the
     *                           caller copies in its own process.
     */
    public function copy(string $source, string $target, \Closure $onProgress): ?Result
    {
        $total = (int) (@filesize($source) ?: 0);
        $pipes = [];
        $process = @proc_open(
            [...($this->phpPrefix ?? PhpCliCommand::prefix()), $this->script, $source, $target],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            return null;
        }
        fclose($pipes[0]);

        $exitCode = -1;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }
            clearstatcache(true, $target);
            $onProgress(min($total, (int) (@filesize($target) ?: 0)), $total);
            usleep(self::POLL_MICROSECONDS);
        }
        $said = (string) stream_get_contents($pipes[1]);
        $reason = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closed = proc_close($process);
        if ($exitCode === -1) {
            $exitCode = $closed;
        }

        if (!str_starts_with($said, 'ready')) {
            return null;
        }
        if ($exitCode !== 0) {
            return Result::databaseFailure('Failed to create database backup: ' . ($reason !== '' ? $reason : 'the copy ended with code ' . $exitCode))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $onProgress($total, $total);

        return Result::success('Copied the database.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The child's side, which `bin/backup-copy.php` runs after it writes `ready`: copies `$source`
     * into `$target` with one `VACUUM INTO` through a connection of its own. The child writes a
     * failure's reason for the parent, which logs it in the failure it returns, so the child logs
     * nothing itself.
     *
     * @return Result<null>
     */
    public static function vacuumInto(string $source, string $target): Result
    {
        try {
            $db = new SqliteConnection($source, SQLITE3_OPEN_READWRITE);
        } catch (\Throwable $e) {
            return Result::databaseFailure($e->getMessage());
        }
        // The child waits for a lock on the database as long as the app's connections do.
        $db->busyTimeout(SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS);
        $vacuum = $db->prepare('VACUUM INTO :target');
        if ($vacuum === false) {
            $failure = Result::databaseFailure($db->lastErrorMsg());
            $db->close();

            return $failure;
        }
        $vacuum->bindValue(':target', $target, SQLITE3_TEXT);
        $copied = $vacuum->execute();
        $vacuum->close();
        $result = $copied === false ? Result::databaseFailure($db->lastErrorMsg()) : Result::success();
        $db->close();

        return $result;
    }
}
