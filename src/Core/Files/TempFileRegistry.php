<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\RowCast;

/**
 * The ledger of media-output temp files this install has handed out.
 *
 * A row is written when a path is handed out and dropped when the file is consumed or
 * removed, so what remains is the set of files whose owner never finished. Under
 * {@see TempPlacement::Beside} a `.tmp/` folder in a library belongs to no process in
 * particular, so whether a file is abandoned can no longer be read off its path.
 * {@see \App\Tasks\Housekeeping\TempDirectorySweeper} deletes the entries whose process is dead
 * and that are older than
 * {@see \App\Config\SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS}, both conditions, for
 * the reasons on that class.
 *
 * The ledger is a hint and never the authority. A row can be missing for a file that
 * exists, after a crash between `random_bytes()` and the insert or a pruned `runtime.db`.
 * The scan's directory walk therefore carries a backstop that sweeps an old `.tmp/` entry
 * with no row, and nothing here decides correctness. A failed write is logged and the task
 * carries on, because refusing to remux over a bookkeeping row is the wrong trade in both
 * directions.
 *
 * Rows live in `runtime.db` per the placement rule on {@see \App\Core\Database\RuntimeDatabase}:
 * the app produces them about itself, losing them costs nothing, and they have no business
 * in a backup.
 */
class TempFileRegistry
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase                       $mainDatabase,
        SqliteRunnerFactory                   $sqliteRunnerFactory,
        private readonly RuntimeProcessContext $runtimeProcessContext,
        private readonly LoggerInterface       $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Record that `$path` has been handed out as the output temp for `$sourcePath`.
     *
     * @return Result<null>
     */
    public function remember(string $path, string $sourcePath): Result
    {
        $stmt = $this->db->prepare(
            'INSERT INTO "runtime"."temp_files" (path, source_path, process_token, pid, created_at)
             VALUES (:path, :source, :token, :pid, :now)
             ON CONFLICT(path) DO UPDATE SET
                source_path   = excluded.source_path,
                process_token = excluded.process_token,
                pid           = excluded.pid,
                created_at    = excluded.created_at',
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare the temp-file registry write.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':source', $sourcePath, SQLITE3_TEXT);
        $stmt->bindValue(':token', $this->runtimeProcessContext->getProcessToken(), SQLITE3_TEXT);
        $stmt->bindValue(':pid', getmypid() === false ? 0 : getmypid(), SQLITE3_INTEGER);
        $stmt->bindValue(':now', DbClock::now(), SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'TempFileRegistry remember') === false) {
            return Result::databaseFailure('Failed to record a temp file.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Temp file recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Drops the row for `$path`, whose file was installed, deleted, or never produced.
     *
     * Whether a row was there does not matter. A caller that cleans up twice, or cleans up
     * a path it never registered, is not doing anything wrong.
     *
     * @return Result<null>
     */
    public function forget(string $path): Result
    {
        $stmt = $this->db->prepare('DELETE FROM "runtime"."temp_files" WHERE path = :path');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare the temp-file registry delete.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'TempFileRegistry forget') === false) {
            return Result::databaseFailure('Failed to clear a temp file record.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Temp file record cleared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every recorded temp file older than `$cutoff`, as `path => pid`.
     *
     * The result is bounded by how many temp files an install has open at once, not by the
     * size of the library. On a healthy install that is a single-digit number, and on a
     * sick one it is however many tasks died.
     *
     * @return Result<array<string, int>>
     */
    public function abandonedBefore(string $cutoff): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT path, pid FROM "runtime"."temp_files" WHERE created_at < :cutoff ORDER BY created_at',
            [':cutoff' => [$cutoff, SQLITE3_TEXT]],
            'abandonedBefore',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            $path = RowCast::string($row['path'] ?? null);
            if ($path === '') {
                continue;
            }
            $rows[$path] = RowCast::int($row['pid'] ?? null);
        }

        return Result::successWithArray($rows, 'Abandoned temp files loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every recorded temp file the process `$pid` was handed, as `path => pid`, which a canceled
     * or stopped run's worker leaves when it is ended before it cleans up.
     *
     * @return Result<array<string, int>>
     */
    public function recordedBy(int $pid): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT path, pid FROM "runtime"."temp_files" WHERE pid = :pid ORDER BY created_at',
            [':pid' => [$pid, SQLITE3_INTEGER]],
            'recordedBy',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            $path = RowCast::string($row['path'] ?? null);
            if ($path !== '') {
                $rows[$path] = RowCast::int($row['pid'] ?? null);
            }
        }

        return Result::successWithArray($rows, 'Temp files of one process loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every recorded temp file issued for `$sourcePath`, as `path => pid`.
     *
     * {@see OutputTempPathProvider} asks it before issuing a new path for the same file, so a
     * run that was stopped mid-write leaves its partial output only until the next run.
     *
     * @return Result<array<string, int>>
     */
    public function issuedFor(string $sourcePath): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT path, pid FROM "runtime"."temp_files" WHERE source_path = :source ORDER BY created_at',
            [':source' => [$sourcePath, SQLITE3_TEXT]],
            'issuedFor',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            $path = RowCast::string($row['path'] ?? null);
            if ($path !== '') {
                $rows[$path] = RowCast::int($row['pid'] ?? null);
            }
        }

        return Result::successWithArray($rows, 'Temp files for one source loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a process that is alive holds a name recorded in the folder `$directory`, whose file it
     * may not have written yet.
     *
     * @return Result<bool>
     */
    public function isAwaitedIn(string $directory): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT path, pid FROM "runtime"."temp_files"',
            [],
            'isAwaitedIn',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $awaited = array_any($fetchResult->getValue(), static function (array $row) use ($directory): bool {
            $pid = RowCast::int($row['pid'] ?? null);

            return PathNormalizer::equalsOnDisk(dirname(RowCast::string($row['path'] ?? null)), $directory)
                && $pid > 0 && ProcessUtils::isAlive($pid);
        });

        return Result::successWithBool($awaited, 'Temp files of one folder looked up.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The file `$path` was recorded for, or '' when it has no row. For the source a finished move
     * set aside, that file is the copy at the destination.
     *
     * @return Result<string>
     */
    public function sourceOf(string $path): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT source_path FROM "runtime"."temp_files" WHERE path = :path LIMIT 1',
            [':path' => [$path, SQLITE3_TEXT]],
            'sourceOf',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithString(
            RowCast::string($fetchResult->getValue()[0]['source_path'] ?? null),
            'Temp file source looked up.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether `$path` is a temp file this install knows about.
     *
     * The scan's backstop asks this about a `.tmp/` entry it found on disk: a recorded one
     * is swept by the sweeper's own rules (which can see the PID), an unrecorded one is
     * the crashed-before-the-insert case the backstop exists for.
     *
     * @return Result<bool>
     */
    public function isRecorded(string $path): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT 1 AS present FROM "runtime"."temp_files" WHERE path = :path LIMIT 1',
            [':path' => [$path, SQLITE3_TEXT]],
            'isRecorded',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithBool(
            $fetchResult->getValue() !== [],
            'Temp file record looked up.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many bytes the outstanding temp files hold on disk.
     *
     * Under the default placement there is no single directory to measure, because the
     * output sits beside whatever it is replacing. The ledger knows every path, so it can
     * answer what Settings → Trash asks.
     *
     * @return Result<int>
     */
    public function outstandingBytes(): Result
    {
        $listResult = $this->abandonedBefore(DbClock::now());
        if ($listResult->isFailure()) {
            return $listResult;
        }

        $bytes = 0;
        foreach (array_keys($listResult->getValue()) as $path) {
            $size = @filesize($path);
            if ($size !== false) {
                $bytes += $size;
            }
        }

        return Result::successWithInt($bytes, 'Outstanding temp bytes measured.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
