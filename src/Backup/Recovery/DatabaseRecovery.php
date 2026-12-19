<?php

declare(strict_types=1);

namespace App\Backup\Recovery;

use App\Backup\BackupFileProbe;
use App\Backup\BackupService;
use App\Backup\BackupStaging;
use App\Backup\BackupWorkingFolder;
use App\Backup\RestoreOutcome;
use App\Backup\RestoreSettlement;
use App\Config\Config;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\DatabaseFileInspection;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\DatabaseFileState;
use App\Core\Database\DatabaseRecoveryLock;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\NewDatabaseConsent;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\GzipFile;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Restores a backup file or starts a new database while the main database cannot be opened.
 *
 * The recovery page and bin/restore-backup.php call it after
 * {@see \App\Core\Database\DatabaseStartupCheck} stopped the start, so nothing holds the
 * database open. It reads the backup directory itself rather than the `system_backups`
 * index, which lives in the database that failed. The file it replaces is set aside under a
 * dated name, never deleted. docs/DATABASE_RESTORE.md "Recovery at startup" has the steps.
 *
 * Each change holds {@see DatabaseRecoveryLock} and looks at the file again first, because the
 * caller decided from a look taken earlier. A second choice made at the same moment, from
 * another tab or from the shell, then finds the database the first put in place and stops.
 */
final readonly class DatabaseRecovery
{
    /** How many backups the page and the script list, newest first. */
    public const int LISTED_BACKUPS = 20;

    public function __construct(
        private Config               $config,
        private BackupStaging        $staging,
        private NewDatabaseConsent   $consent,
        private DatabaseDamageMarker  $damageMarker,
        private ResultHandler         $resultHandler,
        private DatabaseFileInspector $inspector,
        private DatabaseRecoveryLock  $lock,
        private BackupFileProbe       $fileProbe,
        private MigrationState        $migrationState,
    ) {}

    /** The database file this recovery replaces. */
    public function databasePath(): string
    {
        return MainDatabase::pathFor($this->config);
    }

    /** The folder the backups are read from. */
    public function backupDirectory(): string
    {
        return BackupService::backupDirFor($this->config);
    }

    /**
     * The newest backups of this app in the backup directory, newest first. Another program's
     * file takes no place among them, and a damaged backup of this app keeps its own.
     *
     * @return list<BackupFile>
     */
    public function backupFiles(): array
    {
        $listed = [];
        foreach ($this->folderFiles() as $file) {
            // Asked newest first, so a full list reads no file it would not show.
            if (count($listed) === self::LISTED_BACKUPS) {
                break;
            }
            if ($this->fileProbe->mayBeOwn($file->path)) {
                $listed[] = $file;
            }
        }

        return $listed;
    }

    /**
     * Every file in the backup directory that is named as a backup, newest first.
     *
     * @return list<BackupFile>
     */
    private function folderFiles(): array
    {
        $directory = rtrim($this->backupDirectory(), '/\\');
        // A copy a start made before a restore landed counts too while it waits beside the
        // database for the app to move it into the backup folder.
        $paths = array_merge(
            glob($directory . '/*.db') ?: [],
            glob($directory . '/*.db' . GzipFile::SUFFIX) ?: [],
            BackupWorkingFolder::waitingCopies(BackupWorkingFolder::besideDatabase($this->databasePath())),
        );

        // The backup folder may be the database folder, and nothing there but a backup may
        // be offered, least of all the file that failed.
        $excluded = [
            PathNormalizer::onDiskKey($this->databasePath()) => true,
            PathNormalizer::onDiskKey(dirname($this->databasePath()) . '/' . RuntimeDatabase::DB_FILE_NAME) => true,
        ];
        $files = [];
        foreach ($paths as $path) {
            if (!is_file($path) || isset($excluded[PathNormalizer::onDiskKey($path)])) {
                continue;
            }
            $files[] = new BackupFile(
                basename($path),
                $path,
                (int) @filesize($path),
                (int) @filemtime($path),
            );
        }

        usort($files, static fn(BackupFile $a, BackupFile $b): int => $b->modifiedAt <=> $a->modifiedAt);

        return $files;
    }

    /**
     * Puts the backup named `$fileName` in place of the database.
     *
     * The backup is staged beside the database and judged first, so a refused backup changes
     * nothing. Only then is the current file set aside and the staged one renamed in.
     *
     * @param (\Closure(RestoreStep, string): void)|null $onStep Told each step as it begins and where the backup is copied, for the progress page.
     * @return Result<string> A success message naming where the replaced file went.
     */
    public function restore(string $fileName, ?\Closure $onStep = null): Result
    {
        return $this->lock->run(fn(): Result => $this->restoreLocked($fileName, $onStep ?? static function (RestoreStep $step, string $stagingPath): void {}));
    }

    /**
     * @param \Closure(RestoreStep, string): void $onStep
     * @return Result<string>
     */
    private function restoreLocked(string $fileName, \Closure $onStep): Result
    {
        $refusal = $this->refusalFor($this->inspector->inspectWithoutTrace($this->databasePath()));
        if ($refusal !== null) {
            return $refusal;
        }

        $backup = $this->findBackup($fileName);
        if ($backup === null) {
            return Result::fileNotFoundFailure(
                'No backup named ' . LogText::name($fileName) . ' is in ' . LogText::path($this->backupDirectory()) . '.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $dbPath = $this->databasePath();
        $stagingPath = SqliteFileSwap::stagingPath($dbPath);

        try {
            $refusal = $this->stageAndJudge($backup, $stagingPath, $onStep);
            if ($refusal !== null) {
                return $refusal;
            }

            // The runs that waited in the backup end before the file is put in place, and no id
            // runtime.db holds is issued again. See RestoreSettlement.
            $floors = RestoreSettlement::floorsOfFiles($dbPath, $this->runtimePath())->log($this->resultHandler, __METHOD__);
            $settled = $floors->isSuccess()
                ? RestoreSettlement::settle($stagingPath, $floors->getValue())->log($this->resultHandler, __METHOD__)
                : $floors;
            if ($settled->isFailure()) {
                return Result::runtimeFailure(
                    'The tasks waiting in the backup could not be ended, so nothing was changed. ' . ReaderMessage::of($settled),
                )->withCause($settled)->withCategory(LogCategory::forClass(self::class));
            }

            // Staging can take a minute, so the file is looked at again before it is moved.
            $refusal = $this->refusalFor($this->inspector->inspect($dbPath));
            if ($refusal !== null) {
                return $refusal;
            }

            $onStep(RestoreStep::SetAside, $stagingPath);
            $setAside = SqliteFileSwap::setAside($dbPath)->log($this->resultHandler, __METHOD__);
            if ($setAside->isFailure()) {
                return $setAside;
            }

            $swapped = SqliteFileSwap::swapIntoPlace($stagingPath, $dbPath)->log($this->resultHandler, __METHOD__);
            if ($swapped->isFailure()) {
                return Result::fileSystemFailure(
                    'The backup could not be moved into place. ' . self::keptNote($setAside->getValue()),
                )->withCategory(LogCategory::forClass(self::class))->withCause($swapped);
            }
        } finally {
            foreach (['', '-wal', '-shm'] as $suffix) {
                if (is_file($stagingPath . $suffix)) {
                    @unlink($stagingPath . $suffix);
                }
            }
            // The copy is gone or in place, so this restore stops holding it from the next start.
            SqliteFileSwap::releaseStaging($stagingPath);
        }

        $this->damageMarker->forget($this->databasePath());
        $this->consent->clear();
        self::leaveReport($this->databasePath(), $backup, Cast::toInt($settled->getValue()), $this->resultHandler);
        // A backup from an older schema is the backup of everything the update that brings it up
        // to date changes, so that update starts from it and makes no copy of its own.
        $this->migrationState->startFromRestoredBackup(BackupFileProbe::schemaVersion($this->databasePath()) ?? 0, SchemaMigrator::SCHEMA_VERSION, $backup->path)
            ->log($this->resultHandler, __METHOD__);

        $message = 'Restored ' . $backup->name . '. ' . self::keptNote($setAside->getValue()) . $this->setAsideParkedRestore();

        // Warning, so the replacement shows on the Events page once the caller logs it.
        return Result::successWithString($message, $message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Sets the current database aside and lets the next start build a new, empty one.
     *
     * The new database imports the libraries and the connections from the copy Tabularr keeps of
     * them beside config.json, so they stay. A library scan indexes the files again.
     *
     * @return Result<string> A success message naming where the replaced file went.
     */
    public function startNew(): Result
    {
        return $this->lock->run(fn(): Result => $this->startNewLocked());
    }

    /** @return Result<string> */
    private function startNewLocked(): Result
    {
        $refusal = $this->refusalFor($this->inspector->inspect($this->databasePath()));
        if ($refusal !== null) {
            return $refusal;
        }

        $setAside = SqliteFileSwap::setAside($this->databasePath())->log($this->resultHandler, __METHOD__);
        if ($setAside->isFailure()) {
            return $setAside;
        }

        if (!$this->consent->grant()) {
            return Result::fileSystemFailure(
                'The choice to start a new database could not be saved in the runtime folder. '
                . self::keptNote($setAside->getValue()),
            )->withCategory(LogCategory::forClass(self::class));
        }
        $this->damageMarker->forget($this->databasePath());

        $message = 'Started a new database. ' . self::keptNote($setAside->getValue()) . $this->setAsideParkedRestore();

        // Warning, so the replacement shows on the Events page once the caller logs it.
        return Result::successWithString($message, $message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Why the database may not be replaced, from a look at it inside the lock, or null.
     *
     * A file that opens is no longer the one the choice was made about, and one that exists
     * but cannot be opened may be fine, so neither is touched.
     *
     * @return Result<never>|null
     */
    private function refusalFor(DatabaseFileInspection $inspection): ?Result
    {
        // Its recovery files may hold the only copy of the database, and a start settles it.
        if (is_file(SqliteFileSwap::journalPath($this->databasePath()))) {
            return Result::runtimeFailure(
                'A restore was interrupted while it was put in place, so nothing was changed. Start Tabularr again, which finishes it or takes it back.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $state = $inspection->state;
        if ($state === DatabaseFileState::Usable) {
            return Result::runtimeFailure('The database opens now, so nothing was changed.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($state === DatabaseFileState::Unopenable) {
            return Result::runtimeFailure('The database file exists but cannot be opened, so nothing was changed. The file may be fine.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return null;
    }

    /**
     * Sets aside a restore parked for the next start, with its config and report, and says
     * where it went. The next start would otherwise put it in place over this choice.
     */
    private function setAsideParkedRestore(): string
    {
        $dbPath = $this->databasePath();
        $parked = SqliteFileSwap::pendingPath($dbPath);
        if (!is_file($parked)) {
            return '';
        }

        $setAside = SqliteFileSwap::setAside($parked)->log($this->resultHandler, __METHOD__);
        // Its companions, and what is left of one it replaced, which the next start would put back.
        foreach (glob($parked . '*') ?: [] as $sidecar) {
            if (is_file($sidecar) && !str_contains($sidecar, SqliteFileSwap::SET_ASIDE_INFIX)) {
                SqliteFileSwap::setAside($sidecar)->log($this->resultHandler, __METHOD__);
            }
        }

        return $setAside->isSuccess() && $setAside->getValue() !== ''
            ? ' A restore that was waiting for a restart was set aside at ' . $setAside->getValue() . '.'
            : '';
    }

    /** A file named by hand is judged by what it holds, so the refusal says why. */
    public function findBackup(string $fileName): ?BackupFile
    {
        foreach ($this->folderFiles() as $file) {
            if ($file->name === $fileName) {
                return $file;
            }
        }

        return null;
    }

    /**
     * Builds the backup at `$stagingPath` and returns why it may not become the database, or null.
     *
     * @param \Closure(RestoreStep, string): void $onStep Told when the copy and the check begin.
     * @return Result<never>|null
     */
    private function stageAndJudge(BackupFile $backup, string $stagingPath, \Closure $onStep): ?Result
    {
        $onStep(RestoreStep::Copy, $stagingPath);
        $staged = $this->staging->materialiseSource($backup->path, $stagingPath)->log($this->resultHandler, __METHOD__);
        if ($staged->isFailure()) {
            return Result::fileSystemFailure(ReaderMessage::of($staged))->withCause($staged)->withCategory(LogCategory::forClass(self::class));
        }
        $onStep(RestoreStep::Check, $stagingPath);

        return $this->staging->schemaRefusal($backup->path, $stagingPath, SchemaMigrator::SCHEMA_VERSION)
            ?? $this->staging->contentRefusal($backup->path, $stagingPath);
    }

    /** runtime.db, which lies beside the database. */
    private function runtimePath(): string
    {
        return dirname($this->databasePath()) . '/' . RuntimeDatabase::DB_FILE_NAME;
    }

    /**
     * Leaves the report of this restore for the start that opens it.
     *
     * That start realigns the schedules the backup brought, as {@see \App\Backup\PendingRestoreReport}
     * does for a restore that waited for a start, so the overdue ones do not all run at once. It
     * shows the report too. A report that cannot be written costs the dialog and the realignment,
     * and the restore stands. {@see NewerDataRestore} leaves the same report.
     */
    public static function leaveReport(string $dbPath, BackupFile $backup, int $endedRuns, ResultHandler $resultHandler): void
    {
        $outcome = new RestoreOutcome(
            backupId           : 0,
            backupName         : $backup->name,
            backupTakenAt      : DbClock::fromTimestamp($backup->modifiedAt),
            restoredAt         : DbClock::now(),
            safetyBackupName   : '',
            schedulesRealigned : [],
            migrating          : false,
            deferred           : true,
            configRecoveredPath: '',
            notes              : RestoreSettlement::endedRunsNotes($endedRuns),
        );
        $json = Json::encodeValue($outcome->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?? '';
        if (!SqliteFileSwap::leaveLandedReport($dbPath, $json)) {
            Result::fileSystemFailure(
                'The report of the restore could not be written to ' . SqliteFileSwap::applicableReportPath($dbPath)
                . ', so the next start does not realign the schedules.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class))->log($resultHandler, __METHOD__);
        }
    }

    /** Says where the replaced file went, or that there was none. */
    private static function keptNote(string $setAsidePath): string
    {
        return $setAsidePath === ''
            ? 'There was no database file to keep.'
            : 'The previous file is kept at ' . $setAsidePath . '.';
    }
}
