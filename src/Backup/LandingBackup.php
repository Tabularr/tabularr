<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\DatabaseFileState;
use App\Core\Database\OutgoingBackup;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;

/**
 * Backs up the outgoing database at a start, just before a waiting restore lands over it.
 *
 * The restore was asked for earlier, and its own backup is from that time, so what was done since
 * is only in the file about to be replaced. {@see \App\Kernel\Bootstrap} hands it to
 * {@see \App\Core\Database\SqliteFileSwap::applyPending()}. It runs before the app opens its database, so it reads
 * the file itself and makes no `system_backups` row.
 *
 * {@see WaitingCopy} makes the copy in {@see BackupWorkingFolder} beside the database, because
 * SQLite cannot lock a file on a CIFS share, and a start has no `FileTransfer` to move it across.
 * It waits there whole until {@see BackupService} moves it into the backup folder, where
 * Settings → Backups adopts it.
 */
final readonly class LandingBackup
{
    /** SQLite's primary result codes that say the file cannot be copied, because its bytes are wrong. */
    private const array DAMAGE_CODES = [11, 26];

    /** SQLite's primary result codes that say another connection holds the file. */
    private const array IN_USE_CODES = [5, 6];

    public function __construct(
        private DatabaseFileInspector $inspector,
        private LoggerInterface       $logger,
        private BackupRunLock         $runLock,
        private WaitingCopy           $copies,
    ) {}

    /**
     * Backs up the database at `$dbPath`, once nothing else has it open.
     *
     * @return Result<OutgoingBackup> A failure says why the restore may not land yet.
     */
    public function take(string $dbPath): Result
    {
        $state = $this->inspector->inspect($dbPath);
        if ($state->state === DatabaseFileState::Missing || $state->state === DatabaseFileState::Empty) {
            return $this->outcome(OutgoingBackup::notNeeded(), 'There is no database to back up.');
        }
        if ($state->state === DatabaseFileState::Unopenable) {
            return Result::fileSystemFailure($state->summary(), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($state->state->isUnreadable()) {
            return $this->outcome(OutgoingBackup::keptAsFile(), $state->summary());
        }

        try {
            $db = new SqliteConnection($dbPath, SQLITE3_OPEN_READWRITE);
        } catch (\Exception $e) {
            return Result::fileSystemFailure('The database could not be opened for its backup: ' . $e->getMessage() . '.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        try {
            $db->busyTimeout(SettingsRegistry::DATABASE_STARTUP_BUSY_TIMEOUT_MS);

            return $this->takeFrom($db, $dbPath);
        } finally {
            $db->close();
        }
    }

    /** @return Result<OutgoingBackup> */
    private function takeFrom(SqliteConnection $db, string $dbPath): Result
    {
        // Leaving WAL mode needs the file to itself, so this is what says whether another process
        // still has it open. It also folds the -wal into the file. The next open turns WAL on again.
        $mode = $db->querySingle('PRAGMA journal_mode = DELETE');
        if ($mode === false) {
            return $this->refusedBySqlite($db);
        }
        if (strtolower(Cast::toString($mode)) !== 'delete') {
            return $this->inUse();
        }
        if (!$this->copies->isOn($db, 'backups.auto_backup_before_restore')) {
            return $this->outcome(OutgoingBackup::notNeeded(), NameMark::fromStars('*Backup Before Restore* is off.'));
        }

        // A backup that was stopped while it copied left its half copy, which goes before this
        // copy needs its room.
        $this->copies->removeStoppedRuns($dbPath, $this->runLock);

        // Held while the copy sits in its run folder, which a settle in another process
        // removes only when no backup holds the lock.
        return $this->runLock->whileRunning(fn(): Result => $this->copy($db, $dbPath));
    }

    /** @return Result<OutgoingBackup> */
    private function copy(SqliteConnection $db, string $dbPath): Result
    {
        $this->logger->notice('Backing up the database before the waiting restore replaces it.', LogCategory::forClass(self::class));
        $made = $this->copies->make($db, $dbPath, 'pre_restore_' . AppVersion::display() . '_' . gmdate('Ymd_His'));
        if ($made->refusedBySqlite) {
            return $this->refusedBySqlite($db);
        }
        if ($made->damage !== '') {
            return $this->outcome(OutgoingBackup::keptAsFile(), $made->damage);
        }
        if ($made->notTakenBecause !== '') {
            return $this->notTaken($made->notTakenBecause);
        }

        return $this->outcome(OutgoingBackup::at($made->path), 'Backed up the database the restore replaces to ' . $made->path
            . '. Tabularr moves it to ' . $made->backupFolder . '.', LogLevel::Info);
    }

    /**
     * What SQLite's last error means for the landing: wrong bytes keep the file, and anything
     * else makes the restore wait.
     *
     * @return Result<OutgoingBackup>
     */
    private function refusedBySqlite(SqliteConnection $db): Result
    {
        // An extended result code carries its primary code in the low byte.
        $code = $db->lastErrorCode() & 0xFF;
        if (in_array($code, self::DAMAGE_CODES, true)) {
            return $this->outcome(OutgoingBackup::keptAsFile(), 'The database cannot be copied: ' . $db->lastErrorMsg() . '.');
        }

        return in_array($code, self::IN_USE_CODES, true) ? $this->inUse() : $this->notTaken('SQLite says: ' . $db->lastErrorMsg());
    }

    /** @return Result<OutgoingBackup> */
    private function inUse(): Result
    {
        return Result::fileSystemFailure('Another process has the database open.', LogLevel::Notice)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<OutgoingBackup> */
    private function notTaken(string $why): Result
    {
        return Result::fileSystemFailure('The database could not be backed up before the restore, because ' . $why . '.', LogLevel::Warning)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<OutgoingBackup> */
    private function outcome(OutgoingBackup $outcome, string $message, LogLevel $level = LogLevel::Verbose): Result
    {
        $this->logger->log($level, $message, LogCategory::forClass(self::class));
        /** @var Result<OutgoingBackup> $result */
        $result = Result::successWithObject($outcome, $message, $level)->withCategory(LogCategory::forClass(self::class));

        return $result;
    }
}
