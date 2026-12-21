<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\GzipFile;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Library\Scanner\Parallel\JobCancelRequests;

/**
 * Settles the `system_backups` rows a backup left at `creating` when its run was stopped.
 *
 * A stop in the task monitor, a service stop, an upgrade of the package, or a kill ends a backup
 * before its last update, and its row stays at `creating`. A version before the working folder
 * also left the half file under the backup's name, which Backup History listed with Restore.
 *
 * It runs only while {@see BackupRunLock} says no backup runs, so every `creating` row it finds
 * belongs to a run that is gone. A row whose file is whole becomes `created`: an archive, which
 * takes its name only once whole, or a database whose header matches its size and which passes
 * the integrity check. Any other row becomes `stopped`, which Restore refuses, with the reason
 * Backup History shows in its metadata: {@see BackupEnd::BY_PERSON} when the job that ran it
 * has a cancel request, which a person's stop sets before the run is ended, and
 * {@see BackupEnd::BY_TABULARR} otherwise. A `stopped` or `failed` row goes a day after it
 * ended, because it has no file. A row whose
 * archive sits beside its `.db` is left to {@see BackupService}, which repoints it. The run
 * folders of the stopped runs go too, each the size of the database.
 *
 * The start of every process runs it without the integrity check, which reads every page of the
 * file and would hold up the start for as long. The background runner runs it whole when it starts,
 * and so do the backup list and Restore. A row whose file needs the check stays `creating` until
 * then, and Restore refuses it meanwhile.
 */
class StoppedBackups
{
    public function __construct(
        private readonly MainDatabase         $mainDatabase,
        private readonly SqliteRunnerFactory  $runnerFactory,
        private readonly BackupRunLock        $runLock,
        private readonly LoggerInterface      $logger,
        private readonly SqliteIntegrityCheck $integrityCheck,
        private readonly JobCancelRequests    $jobs,
    ) {}

    /**
     * Settles every row a stopped run left, when no backup runs.
     *
     * @param bool $checkFiles Whether a whole `.db` is read through by the integrity check. Without
     *                         it, such a row stays `creating` for a later settle.
     * @return Result<int> How many rows changed. A backup that runs leaves all of them for later.
     */
    public function settle(bool $checkFiles = true): Result
    {
        $db = $this->mainDatabase->getDb();
        $settled = $this->runLock->whenNoneRuns(function () use ($db, $checkFiles): int {
            $this->removeStoppedRuns();
            $settled = $this->settleRows($db, $checkFiles);
            $this->removeEndedRows($db);

            return $settled;
        });

        if ($settled === null) {
            return Result::successWithInt(0, 'A backup runs, so the backup rows are settled after it.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($settled, 'Settled ' . CountFormatter::withNoun($settled, 'backup row', 'backup rows') . ' a stopped backup left.', $settled > 0 ? LogLevel::Info : LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether `$path` is a whole SQLite file by its 100-byte header: a valid page count times the
     * page size is the file's size. A run stopped while `VACUUM INTO` wrote leaves a header that
     * is zeros or names more pages than the file holds.
     */
    public static function hasCompleteHeader(string $path, int $size): bool
    {
        $header = @file_get_contents($path, false, null, 0, 100);
        if ($header === false || strlen($header) !== 100 || substr($header, 0, 16) !== "SQLite format 3\0") {
            return false;
        }

        /** @var array{pageSize: int, changeCounter: int, pageCount: int, validFor: int}|false $fields */
        $fields = unpack('npageSize/x6/NchangeCounter/NpageCount/x60/NvalidFor', substr($header, 16));
        if ($fields === false) {
            return false;
        }

        $pageSize = $fields['pageSize'] === 1 ? 65536 : $fields['pageSize'];
        if ($pageSize < 512 || $pageSize > 65536 || ($pageSize & ($pageSize - 1)) !== 0) {
            return false;
        }

        return $fields['pageCount'] > 0
            && $fields['validFor'] === $fields['changeCounter']
            && $pageSize * $fields['pageCount'] === $size;
    }

    private function settleRows(SqliteConnection $db, bool $checkFiles): int
    {
        $rows = $this->runnerFactory->createStatementRunner($db, $this->logger)->fetchAll(
            'SELECT id, backup_path, metadata_json FROM system_backups WHERE status = :creating',
            [':creating' => [BackupStatus::Creating->value, SQLITE3_TEXT]],
            'StoppedBackups rows',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            $this->logger->warning('Could not read the backup rows a stopped backup may have left: ' . $rows->getMessage(), LogCategory::forClass(self::class));

            return 0;
        }

        $named = $this->rowsByPath($db);
        $settled = 0;
        foreach ($rows->getValue() as $row) {
            $id = Cast::toInt($row['id'] ?? 0);
            $path = Cast::toString($row['backup_path'] ?? '');
            // A file another row names is that backup's, as when two backups of one name ran in
            // one second and this one stopped. Its own copy never landed.
            $verdict = array_diff($named[PathNormalizer::onDiskKey($path)] ?? [], [$id]) !== []
                ? [BackupStatus::Stopped, 0]
                : $this->verdict($path, $checkFiles);
            if ($verdict === null) {
                continue;
            }
            [$status, $size] = $verdict;
            $metadata = Json::decodeArrayOrEmpty(Cast::toString($row['metadata_json'] ?? ''));
            if ($status === BackupStatus::Stopped) {
                $metadata[BackupEnd::REASON] = $this->stoppedBy(Cast::toInt($metadata[BackupEnd::JOB_ID] ?? 0));
                $metadata[BackupEnd::ENDED_AT] = DbClock::now();
            }
            $update = $this->runnerFactory->createStatementRunner($db, $this->logger)->execute(
                'UPDATE system_backups SET status = :status, backup_size_bytes = :size, metadata_json = :metadata WHERE id = :id AND status = :creating',
                [
                    ':status'   => [$status->value, SQLITE3_TEXT],
                    ':size'     => [$size, SQLITE3_INTEGER],
                    ':metadata' => [Json::encodeStored($metadata) ?? '{}', SQLITE3_TEXT],
                    ':id'       => [$id, SQLITE3_INTEGER],
                    ':creating' => [BackupStatus::Creating->value, SQLITE3_TEXT],
                ],
                'StoppedBackups settle',
                LogCategory::forClass(self::class),
            );
            if ($update->isFailure()) {
                $this->logger->warning('Could not settle backup row id=' . $id . ': ' . $update->getMessage(), LogCategory::forClass(self::class));
                continue;
            }
            if ($update->getValue() < 1) {
                continue;
            }
            $settled++;
            $this->logger->info(
                $status === BackupStatus::Created
                    ? 'A backup whose run was stopped after its copy was whole is listed as created: ' . LogText::path($path)
                    : 'A backup whose run was stopped before it finished is listed as stopped: ' . ($path === '' ? 'row id=' . $id : LogText::path($path)),
                LogCategory::forClass(self::class),
            );
        }

        return $settled;
    }

    /**
     * Who stopped the backup the job `$jobId` ran: a person when the job has a cancel request,
     * and Tabularr when it has none, when no job ran it, or when the job is gone.
     */
    private function stoppedBy(int $jobId): string
    {
        if ($jobId < 1) {
            return BackupEnd::BY_TABULARR;
        }
        $asked = $this->jobs->isCancelRequested($jobId);

        return $asked->isSuccess() && $asked->getValue() === true ? BackupEnd::BY_PERSON : BackupEnd::BY_TABULARR;
    }

    /**
     * Removes the rows of the backups that were stopped or that failed more than
     * {@see SettingsRegistry::ENDED_BACKUP_ROW_SECONDS} ago and name no file. A row from before
     * the time it ended was kept counts from when it was written. A stopped row that still names
     * the half file an earlier version left stays for retention, which deletes the file with it,
     * because without its row the file would be taken for a backup.
     */
    private function removeEndedRows(SqliteConnection $db): void
    {
        $runner = $this->runnerFactory->createStatementRunner($db, $this->logger);
        $rows = $runner->fetchAll(
            "SELECT id, backup_path FROM system_backups
              WHERE status IN (:stopped, :failed)
                AND COALESCE(json_extract(CASE WHEN json_valid(metadata_json) THEN metadata_json END, '$." . BackupEnd::ENDED_AT . "'), created_at) < :cutoff",
            [
                ':stopped' => [BackupStatus::Stopped->value, SQLITE3_TEXT],
                ':failed'  => [BackupStatus::Failed->value, SQLITE3_TEXT],
                ':cutoff'  => [DbClock::fromTimestamp(time() - SettingsRegistry::ENDED_BACKUP_ROW_SECONDS), SQLITE3_TEXT],
            ],
            'StoppedBackups ended rows',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            $this->logger->warning('Could not read the rows of the backups that ended without a file: ' . $rows->getMessage(), LogCategory::forClass(self::class));

            return;
        }
        $removed = 0;
        foreach ($rows->getValue() as $row) {
            $path = Cast::toString($row['backup_path'] ?? '');
            if ($path !== '' && is_file($path)) {
                continue;
            }
            $delete = $runner->execute(
                'DELETE FROM system_backups WHERE id = :id',
                [':id' => [Cast::toInt($row['id'] ?? 0), SQLITE3_INTEGER]],
                'StoppedBackups remove ended row',
                LogCategory::forClass(self::class),
            );
            $removed += $delete->isSuccess() ? $delete->getValue() : 0;
        }
        if ($removed > 0) {
            $this->logger->info('Removed ' . CountFormatter::withNoun($removed, 'row', 'rows') . ' of backups that were stopped or failed a day ago.', LogCategory::forClass(self::class));
        }
    }

    /**
     * The ids of the rows that name each path, keyed by {@see PathNormalizer::onDiskKey()}.
     *
     * @return array<string, list<int>>
     */
    private function rowsByPath(SqliteConnection $db): array
    {
        $rows = $this->runnerFactory->createStatementRunner($db, $this->logger)->fetchAll(
            "SELECT id, backup_path FROM system_backups WHERE backup_path <> ''",
            [],
            'StoppedBackups paths',
            LogCategory::forClass(self::class),
        );
        $named = [];
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $row) {
            $named[PathNormalizer::onDiskKey(Cast::toString($row['backup_path'] ?? ''))][] = Cast::toInt($row['id'] ?? 0);
        }

        return $named;
    }

    /**
     * What a row whose run is gone becomes, with its file's size, or null to leave it as it is:
     * an archive beside a missing `.db`, a whole `.db` when `$checkFiles` is off, or a file the
     * integrity check could not read.
     *
     * @return array{BackupStatus, int}|null
     */
    private function verdict(string $path, bool $checkFiles): ?array
    {
        if ($path === '' || !is_file($path)) {
            return $path !== '' && !str_ends_with($path, GzipFile::SUFFIX) && is_file($path . GzipFile::SUFFIX)
                ? null
                : [BackupStatus::Stopped, 0];
        }

        $size = @filesize($path);
        $size = $size === false ? 0 : $size;
        if (str_ends_with($path, GzipFile::SUFFIX)) {
            return [BackupStatus::Created, $size];
        }
        if (!self::hasCompleteHeader($path, $size)) {
            return [BackupStatus::Stopped, $size];
        }
        if (!$checkFiles) {
            return null;
        }

        $damage = $this->integrityCheck->findDamageInFile($path);
        if ($damage->isFailure()) {
            $this->logger->notice('A backup a stopped run left stays creating, because its integrity check could not run: ' . $damage->getMessage(), LogCategory::forClass(self::class));

            return null;
        }

        return [$damage->getValue() === [] ? BackupStatus::Created : BackupStatus::Stopped, $size];
    }

    /**
     * Removes the run folders that stopped backups left beside the database, and the working
     * folder when nothing is left in it, as one an earlier version left empty.
     */
    private function removeStoppedRuns(): void
    {
        $livePath = $this->mainDatabase->getDatabasePath();
        if ($livePath === '') {
            return;
        }
        $workingFolder = BackupWorkingFolder::besideDatabase($livePath);
        foreach (BackupWorkingFolder::runs($workingFolder) as $run) {
            BackupWorkingFolder::removeRun($run);
            $this->logger->info('Removed the working copy of a stopped backup: ' . $run, LogCategory::forClass(self::class));
        }
        BackupWorkingFolder::removeIfEmpty($workingFolder);
    }
}
