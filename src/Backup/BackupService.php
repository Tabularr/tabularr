<?php

declare(strict_types=1);

namespace App\Backup;

use App\Backup\Recovery\PreUpdateBackupName;
use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\PendingSchemaMigration;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Files\FileRead;
use App\Core\Files\FileTransfer;
use App\Core\Files\FolderWriteAdvice;
use App\Core\Files\PhpErrorMessage;
use App\Core\Files\PrivateDataFile;
use App\Core\Files\TransferOptions;
use App\Core\Lifecycle\LifecycleSupervision;
use App\Core\Lifecycle\PowerAction;
use App\Core\Lifecycle\PowerIntentFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\GzipFile;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Libraries\ServedConnection;
use App\Scheduling\ScheduleRealigner;
use App\Tasks\Execution\RunningTaskInspector;

class BackupService
{
    /** The metadata key of a row made from a file found in the directory. */
    private const string ADOPTED = 'adopted_from_disk';

    /** The metadata key of an adopted row whose file holds this app's tables. */
    private const string OWN_FILE = 'own_file';

    /** How many more names a backup tries when another backup takes the one it chose as it lands. */
    private const int PLACE_ATTEMPTS = 8;

    public function __construct(
        private readonly MainDatabase       $mainDatabase,
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly LoggerInterface       $logger,
        private readonly SqliteRunnerFactory   $sqliteRunnerFactory,
        private readonly ResultHandler         $resultHandler,
        private readonly Config                $config,
        private readonly DatabaseEpoch         $databaseEpoch,
        private readonly PendingSchemaMigration $pendingSchemaMigration,
        private readonly VersionedCache        $versionedCache,
        private readonly PowerIntentFile       $powerIntentFile,
        private readonly ConfigRestoreSection  $configRestoreSection,
        private readonly ScheduleRealigner     $scheduleRealigner,
        private readonly RestoreReportService  $restoreReportService,
        private readonly DirectoryWriteAccess  $directoryWriteAccess,
        private readonly BackupStaging         $staging,
        private readonly SqliteIntegrityCheck  $integrityCheck,
        private readonly DatabaseDamageMarker  $damageMarker,
        private readonly ConnectionServingSave $connectionServing,
        private readonly RestoreLock           $restoreLock,
        private readonly BackupFileProbe       $fileProbe,
        private readonly RunningTaskInspector  $runningTasks,
        private readonly FileTransfer          $fileTransfer,
        private readonly BackupRunLock         $runLock,
        private readonly StoppedBackups        $stoppedBackups,
        private readonly PrivateDataFile       $privateFiles = new PrivateDataFile(),
        private readonly BackupRoom            $room = new BackupRoom(),
        private readonly BackupCopy            $copier = new BackupCopy(),
    ) {}

    public function getBackupDir(): string
    {
        return self::backupDirFor($this->config);
    }

    /**
     * The backup directory under `$config`, for a caller that cannot open the database
     * this service needs. `db_backup_dir` wins, then `<data root>/backups`, then
     * `<app>/archive/backups` when there is no data root.
     */
    public static function backupDirFor(Config $config): string
    {
        $configured = $config->getDbBackupDir();
        if ($configured !== '') {
            return $configured;
        }

        return dirname(__DIR__, 2) . '/archive/backups';
    }

    /**
     * Moves the backups a start left beside the database into the backup folder, and keeps the
     * count, as a new backup does.
     *
     * {@see \App\Kernel\Bootstrap} calls it once an update finishes, so the backup the update
     * made before its first step is in the backup folder at once and counts toward the backups
     * kept like any other backup.
     */
    public function takeInWaitingBackups(): void
    {
        $db = $this->mainDatabase->getDb();
        $this->syncBackupIndexWithDisk($db);
        $this->pruneOldBackups($db);
    }

    /** @return Result<list<SystemBackup>> */
    public function listBackups(int $limit = 50): Result
    {
        $this->logger->debug('listBackups: limit=' . $limit, LogCategory::forClass(self::class));
        $db = $this->mainDatabase->getDb();

        // The BACKUP DIRECTORY is what a backup actually is; the table only indexes it.
        // Reconcile the index against it before reading, so a wiped or restored database
        // (or a file copied in by hand) does not make a perfectly restorable archive
        // invisible or describe it wrongly. See syncBackupIndexWithDisk().
        $this->syncBackupIndexWithDisk($db);

        // Ordered by age rather than by id, because an adopted row gets its id when it is
        // discovered, which says nothing about when the backup was written. created_at is
        // the one ordering that means newest first for both kinds of row.
        $stmt = $db->prepare('SELECT * FROM system_backups ORDER BY created_at DESC, id DESC LIMIT :limit');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare backup list query.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':limit', max(1, $limit), SQLITE3_INTEGER);

        $result = $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger)->executeWrite($stmt, 'BackupService listBackups');
        if ($result === false) {
            return Result::databaseFailure('Failed to execute backup list query: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $decoded = SystemBackup::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $backup = $decoded->getValue();
            // Hide a backup whose underlying file is gone, because it cannot be restored
            // and only adds a stale row to the history table. The filter applies only when
            // a path is recorded, so it never masks a real record on an empty path. A row
            // still at `creating` is a backup that runs, because the sync above settled every
            // row whose run is gone, and its file reaches its path only when the copy is done,
            // so it is listed, as Creating, rather than leave the previous backup on top.
            //
            // A backup that was stopped or that failed has no file either, and its row is listed for
            // the day it is kept, so a person sees that it did not finish and why. {@see BackupEnd}
            $ended = BackupStatus::tryFrom($backup->status)?->endedWithoutBackup() ?? false;
            if ($backup->backupPath !== '' && $backup->status !== BackupStatus::Creating->value && !$ended && !is_file($backup->backupPath)) {
                $this->logger->debug('listBackups: skipping missing file id=' . $backup->id . ' path=' . LogText::path($backup->backupPath), LogCategory::forClass(self::class));
                continue;
            }
            $rows[] = $backup;
        }

        /** @var Result<list<SystemBackup>> $result */
        $result = Result::successWithArray($rows, 'Backups listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Make the `system_backups` index agree with the backup directory, in both
     * directions: adopt files that have no row, then correct rows that describe their
     * file wrongly. A row of another program's file goes, and the file stays. Each backup of
     * this app is then made the app's account's alone.
     *
     * It is one method, because the two halves are one obligation, that the directory is
     * the truth, and because both callers, {@see listBackups()} and
     * {@see createBackupInternal()}, need both. Split apart, a caller can remember one and
     * forget the other, and the forgotten half is invisible: it does not fail, it describes
     * a good backup incorrectly.
     */
    private function syncBackupIndexWithDisk(SqliteConnection $db): void
    {
        // Heal first. A row repointed from `<name>.db` to the `<name>.db.gz` it was
        // compressed into already indexes that archive, and adoption run before the
        // repoint would see the archive as unindexed and make a second row for it. A copy a
        // start made before a restore landed reaches the folder first, so adoption finds it.
        $this->deliverWaitingCopies();
        $this->settleRows($db);
        $this->judgeAdoptedRows($db);
        $this->adoptUnindexedBackupFiles($db);
        $this->restrictBackupFiles();
    }

    /**
     * Settles what stopped runs left, then corrects rows whose file disagrees with them. Restore
     * runs both before it reads its row, so a row the page drew before it settled is judged as
     * it is now.
     */
    private function settleRows(SqliteConnection $db): void
    {
        $this->stoppedBackups->settle()->log($this->resultHandler, __METHOD__);
        $this->healIndexedBackupRows($db);
    }

    /**
     * Makes every backup in the directory readable by the app's account alone, so one written
     * before backups were made 0600, or copied in by hand, does not stay readable to others.
     * Another program's file keeps its mode, because that program reads it under its own account.
     */
    private function restrictBackupFiles(): void
    {
        $backupDir = $this->getBackupDir();
        if (!is_dir($backupDir)) {
            return;
        }

        foreach ([...(glob($backupDir . '/*.db') ?: []), ...(glob($backupDir . '/*.db' . GzipFile::SUFFIX) ?: [])] as $path) {
            // The mode is read first, because a probe opens the file.
            if ($this->privateFiles->wouldChange($path) && $this->fileProbe->isOwn($path) === true) {
                $this->privateFiles->restrict($path);
            }
        }
    }

    /**
     * Correct rows whose file on disk disagrees with them: a backup stuck at `creating`,
     * or a size that is not the file's.
     *
     * A backup ends up permanently `creating` because of the write order. A backup writes
     * its row first, with `status = 'creating'` and `backup_size_bytes = 0`, and updates it
     * to `created` once `VACUUM INTO` has finished. The row exists before the file so a
     * crash mid-VACUUM leaves a record of the attempt rather than an unexplained file. The
     * snapshot VACUUM takes therefore contains its own row mid-birth, so inside every
     * backup file that backup is frozen at `creating` and 0 B.
     *
     * That surfaces when the backup is restored, because the frozen row becomes the live
     * row and the Settings page reports 0 B and "creating" for a complete 5.87 GB file on
     * disk.
     *
     * The row is what is wrong, so the row is what is corrected. Moving the INSERT after
     * the VACUUM would fix the symptom by reopening the crash hole the ordering closes.
     *
     * The frozen row also points at a file name that does not exist. VACUUM writes
     * `<name>.db`, and compression renames it to `<name>.db.gz` and rebinds the row. The
     * snapshot predates that, so the frozen row names the uncompressed file, which is gone.
     * {@see listBackups()} hides such a row rather than showing it wrongly, and the archive
     * beside it, with no row anyone can find, is adopted as a second one. That is one dead
     * row per restore, with the real config snapshot inside the dead one.
     *
     * A row whose `.db` is missing and whose `.db.gz` is present is therefore repointed
     * rather than skipped. The archive's existence is proof the backup finished, because
     * nothing renames it into place until VACUUM has returned. When the archive already has
     * a row of its own, which a database that accumulated ghosts before this existed has,
     * the superseded row is dropped instead.
     *
     * When no backup runs, {@see StoppedBackups} has already settled every `creating` row,
     * because each one's run is gone. While a backup runs, a row whose file is present is
     * promoted out of `creating` only once that file has gone untouched for
     * {@see SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS}, since the row may be that run's.
     *
     * Age alone does not prove a plain `.db` finished. A process killed during VACUUM
     * leaves a partial file whose header is still zeros, so promotion also needs a SQLite
     * header whose valid page count times its page size is the file's size. A file that
     * fails stays `creating` until no backup runs, and it is never deleted on that evidence.
     */
    private function healIndexedBackupRows(SqliteConnection $db): void
    {
        $query = $db->query('SELECT id, backup_path, backup_size_bytes, status FROM system_backups');
        if ($query === false) {
            $this->logger->warning('Could not read backup rows to reconcile them with disk.', LogCategory::forClass(self::class));
            return;
        }

        $rows = [];
        $indexed = [];
        while ($row = $query->fetchArray(SQLITE3_ASSOC)) {
            $id = Cast::toInt($row['id'] ?? 0);
            $path = Cast::toString($row['backup_path'] ?? '');
            if ($id < 1 || $path === '') {
                continue;
            }
            $rows[] = ['id' => $id, 'path' => $path, 'row' => $row];
            $indexed[PathNormalizer::onDiskKey($path)] = $id;
        }
        $query->finalize();

        $settled = time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS;

        /** @var list<array{id: int, status: string, size: int, path: string}> $repairs */
        $repairs = [];
        /** @var list<int> $superseded */
        $superseded = [];
        foreach ($rows as $entry) {
            $id = $entry['id'];
            $path = $entry['path'];
            $row = $entry['row'];

            if (!is_file($path)) {
                $archive = $path . GzipFile::SUFFIX;
                if (str_ends_with($path, GzipFile::SUFFIX) || !is_file($archive)) {
                    // Unreachable, and neither repaired nor deleted. listBackups() already
                    // hides it, and dropping it would throw away the config snapshot of a
                    // backup that may only be temporarily away, such as one on an unmounted
                    // share or a disconnected drive.
                    continue;
                }
                if (isset($indexed[PathNormalizer::onDiskKey($archive)])) {
                    $superseded[] = $id;
                    continue;
                }
                $size = @filesize($archive);
                $repairs[] = [
                    'id'     => $id,
                    // No age guard: the archive only exists once VACUUM has returned and
                    // compressBackupFile() renamed it into place.
                    'status' => 'created',
                    'size'   => $size === false ? 0 : $size,
                    'path'   => $archive,
                ];
                $indexed[PathNormalizer::onDiskKey($archive)] = $id;
                continue;
            }

            $size = @filesize($path);
            $mtime = @filemtime($path);
            if ($size === false || $mtime === false) {
                continue;
            }

            $status = Cast::toString($row['status'] ?? '');
            // A stopped run's row describes no backup, and the file it names can be another's.
            if ($status === BackupStatus::Stopped->value) {
                continue;
            }
            $healedStatus = $status;
            if ($status === BackupStatus::Creating->value && $mtime <= $settled) {
                if (str_ends_with($path, GzipFile::SUFFIX) || StoppedBackups::hasCompleteHeader($path, $size)) {
                    $healedStatus = 'created';
                } else {
                    $this->logger->notice(
                        'Backup stays creating because its SQLite header does not confirm a complete file: ' . LogText::path($path),
                        LogCategory::forClass(self::class),
                    );
                }
            }
            if ($healedStatus === $status && $size === Cast::toInt($row['backup_size_bytes'] ?? 0)) {
                continue;
            }

            $repairs[] = ['id' => $id, 'status' => $healedStatus, 'size' => $size, 'path' => $path];
        }

        $this->dropSupersededBackupRows($db, $superseded);

        if ($repairs === []) {
            return;
        }

        $update = $db->prepare(
            'UPDATE system_backups SET status = :status, backup_size_bytes = :size, backup_path = :path WHERE id = :id',
        );
        if ($update === false) {
            $this->logger->warning('Failed to prepare the backup-row repair.', LogCategory::forClass(self::class));
            return;
        }

        $runner = $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger);
        foreach ($repairs as $repair) {
            $update->reset();
            $update->bindValue(':status', $repair['status'], SQLITE3_TEXT);
            $update->bindValue(':size', $repair['size'], SQLITE3_INTEGER);
            $update->bindValue(':path', $repair['path'], SQLITE3_TEXT);
            $update->bindValue(':id', $repair['id'], SQLITE3_INTEGER);
            if ($runner->executeWrite($update, 'BackupService healIndexedBackupRows') === false) {
                $this->logger->warning('Could not repair backup row id=' . $repair['id'] . '.', LogCategory::forClass(self::class));
            }
        }

        $this->logger->debug(
            'Corrected ' . count($repairs) . ' backup row(s) from what is on disk.',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Delete rows that name a backup another row already indexes correctly.
     *
     * Such a row is the pre-compression twin of a restored snapshot row. The file it names
     * does not exist and the archive it became is indexed elsewhere, so nothing is lost.
     * The row that survives is the one whose path resolves.
     *
     * @param list<int> $ids
     */
    private function dropSupersededBackupRows(SqliteConnection $db, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $delete = $db->prepare('DELETE FROM system_backups WHERE id = :id');
        if ($delete === false) {
            $this->logger->warning('Failed to prepare the superseded-row cleanup.', LogCategory::forClass(self::class));
            return;
        }

        $runner = $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger);
        foreach ($ids as $id) {
            $delete->reset();
            $delete->bindValue(':id', $id, SQLITE3_INTEGER);
            $runner->executeWrite($delete, 'BackupService dropSupersededBackupRows');
        }

        $this->logger->debug(
            'Dropped ' . count($ids) . ' backup row(s) superseded by the compressed archive they name.',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Give every backup file in the backup directory a `system_backups` row, so the
     * listing describes the DIRECTORY rather than the table's memory of it.
     *
     * The file is the backup. The row is an index over it, carrying what a file name
     * cannot: the config snapshot, the schema version and the status of the run that wrote
     * it. {@see listBackups()} already drops a row whose file is gone, and this closes the
     * other direction. Without it, restoring a backup, wiping the database or moving the
     * app to a new machine leaves a directory full of restorable archives the UI reports as
     * "No backups found", because the only record of them lived inside the database they
     * exist to replace.
     *
     * An adopted row carries what the file proves: its name, its size and its timestamp,
     * read from the `_YYYYMMDD_HHMMSS` token every generated backup name embeds and falling
     * back to the file's mtime. It has no config snapshot, because that lives inside the
     * backup file and {@see readRestoredConfigSnapshot()} reads it from there at restore
     * time, which is why an adopted backup restores as completely as a locally created
     * one.
     *
     * A file that does not hold this app's tables is another program's and gets no row, because
     * a row puts its file under retention.
     */
    private function adoptUnindexedBackupFiles(SqliteConnection $db): void
    {
        $backupDir = $this->getBackupDir();
        if (!is_dir($backupDir)) {
            return;
        }

        $files = array_merge(
            glob($backupDir . '/*.db') ?: [],
            glob($backupDir . '/*.db' . GzipFile::SUFFIX) ?: [],
        );
        if ($files === []) {
            return;
        }

        $known = $this->indexedBackupPaths($db);
        if ($known === null) {
            return;
        }

        // Nothing may adopt a LIVE database, however the directories are configured.
        // `db_backup_dir` is a free-text path and a user can point it at the database
        // directory; indexing tabularr.db or runtime.db as a backup would put the live
        // database under retention, and retention deletes files.
        $livePath = $this->mainDatabase->getDatabasePath();
        $live = $livePath === '' ? [] : [
            PathNormalizer::onDiskKey($livePath) => true,
            PathNormalizer::onDiskKey(dirname($livePath) . '/' . RuntimeDatabase::DB_FILE_NAME) => true,
        ];

        foreach ($files as $path) {
            if (!is_file($path) || str_ends_with($path, BackupArchive::SCRATCH_SUFFIX)) {
                continue;
            }
            $key = PathNormalizer::onDiskKey($path);
            if (isset($known[$key]) || isset($live[$key]) || $this->fileProbe->isOwn($path) !== true) {
                continue;
            }

            $this->adoptBackupFile($db, $path);
        }
    }

    /**
     * Judges each adopted row whose file was never probed, as a row from before the probe is.
     * Another program's file loses its row and stays on disk. A file that cannot be read keeps
     * its row unjudged, and retention leaves it alone.
     */
    private function judgeAdoptedRows(SqliteConnection $db): void
    {
        $query = $db->query('SELECT id, backup_path, metadata_json FROM system_backups');
        if ($query === false) {
            $this->logger->warning('Could not read backup rows to judge their files.', LogCategory::forClass(self::class));
            return;
        }
        /** @var list<SystemBackup> $unjudged */
        $unjudged = [];
        while ($row = $query->fetchArray(SQLITE3_ASSOC)) {
            $backup = SystemBackup::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($backup->isSuccess() && self::isUnjudged($backup->getValue())) {
                $unjudged[] = $backup->getValue();
            }
        }
        $query->finalize();

        $runner = $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger);
        foreach ($unjudged as $backup) {
            $own = is_file($backup->backupPath) ? $this->fileProbe->isOwn($backup->backupPath) : null;
            if ($own === null) {
                continue;
            }
            $statement = $db->prepare($own
                ? 'UPDATE system_backups SET metadata_json = :metadata WHERE id = :id'
                : 'DELETE FROM system_backups WHERE id = :id');
            if ($statement === false) {
                $this->logger->warning('Could not judge backup row id=' . $backup->id . '.', LogCategory::forClass(self::class));
                continue;
            }
            $statement->bindValue(':id', $backup->id, SQLITE3_INTEGER);
            if ($own) {
                $statement->bindValue(':metadata', (string) Json::encodeValue([...$backup->metadata, self::OWN_FILE => true]), SQLITE3_TEXT);
            }
            if ($runner->executeWrite($statement, 'BackupService judgeAdoptedRows') === false) {
                $this->logger->warning('Could not judge backup row id=' . $backup->id . '.', LogCategory::forClass(self::class));
            } elseif (!$own) {
                $this->logger->info('Left out of the backups, because it is not Tabularr\'s: ' . LogText::path($backup->backupPath), LogCategory::forClass(self::class));
            }
        }
    }

    /** Whether the file came from the directory and nothing has said yet that it is this app's. */
    private static function isUnjudged(SystemBackup $backup): bool
    {
        return ($backup->metadata[self::ADOPTED] ?? false) === true && ($backup->metadata[self::OWN_FILE] ?? false) !== true;
    }

    /**
     * Every `backup_path` the table knows, keyed for comparison, or null when the read
     * failed. Adoption is then skipped rather than risking a duplicate row for a backup
     * that is already indexed.
     *
     * @param int $exceptId A row left out, the backup that asks for its own name.
     * @return array<string, true>|null
     */
    private function indexedBackupPaths(SqliteConnection $db, int $exceptId = 0): ?array
    {
        $query = $db->query('SELECT id, backup_path FROM system_backups');
        if ($query === false) {
            $this->logger->warning('Could not read indexed backup paths; skipping folder adoption.', LogCategory::forClass(self::class));
            return null;
        }

        $known = [];
        while ($row = $query->fetchArray(SQLITE3_ASSOC)) {
            $path = Cast::toString($row['backup_path'] ?? '');
            if ($path !== '' && Cast::toInt($row['id'] ?? 0) !== $exceptId) {
                $known[PathNormalizer::onDiskKey($path)] = true;
            }
        }
        $query->finalize();

        return $known;
    }

    private function adoptBackupFile(SqliteConnection $db, string $path): void
    {
        $name = basename($path);
        $name = str_ends_with($name, GzipFile::SUFFIX)
            ? substr($name, 0, -strlen(GzipFile::SUFFIX))
            : $name;
        $name = substr($name, 0, -strlen('.db'));

        $stmt = $db->prepare(
            'INSERT INTO system_backups
                (backup_name, backup_path, backup_size_bytes, status, metadata_json, created_at)
             VALUES
                (:backup_name, :backup_path, :size, :status, :metadata_json, :created_at)',
        );
        if ($stmt === false) {
            $this->logger->warning('Failed to prepare adoption insert for ' . LogText::path($path), LogCategory::forClass(self::class));
            return;
        }

        $stmt->bindValue(':backup_name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':backup_path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':size', (int) @filesize($path), SQLITE3_INTEGER);
        $stmt->bindValue(':status', 'created', SQLITE3_TEXT);
        $metadataJson = Json::encodeValue([self::ADOPTED => true, self::OWN_FILE => true]);
        if ($metadataJson === null) {
            Result::invalidJsonFailure('Could not encode adopted backup metadata for storage.')->log($this->resultHandler, __METHOD__);
            return;
        }
        $stmt->bindValue(':metadata_json', $metadataJson, SQLITE3_TEXT);
        $stmt->bindValue(':created_at', self::backupFileTimestamp($path, $name), SQLITE3_TEXT);

        if ($this->sqliteRunnerFactory->createStatementRunner($db, $this->logger)
                ->executeWrite($stmt, 'BackupService adoptBackupFile') === false) {
            $this->logger->warning('Failed to index backup file ' . LogText::path($path) . ': ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
            return;
        }

        $this->logger->info('Indexed a backup file found on disk: ' . LogText::path($path), LogCategory::forClass(self::class));
    }

    /**
     * When a backup file was written, as a UTC `Y-m-d H:i:s` string.
     *
     * The filename's own `_YYYYMMDD_HHMMSS` token wins over the file's mtime because it
     * survives what mtime does not: copying the directory to another machine, restoring
     * it from an archive, or syncing it. mtime is the fallback for a hand-named file.
     */
    private static function backupFileTimestamp(string $path, string $name): string
    {
        if (preg_match('/(\d{8})_(\d{6})/', $name, $matches) === 1) {
            $stamp = \DateTimeImmutable::createFromFormat(
                'Ymd His',
                $matches[1] . ' ' . $matches[2],
                new \DateTimeZone('UTC'),
            );
            if ($stamp !== false) {
                return $stamp->format('Y-m-d H:i:s');
            }
        }

        $mtime = @filemtime($path);

        return DbClock::fromTimestamp($mtime === false ? time() : $mtime);
    }

    /**
     * @param int $jobId The job that runs the backup, or 0 for none. Its row keeps it, so a backup
     *                   that stops says whether a person stopped that job. {@see BackupEnd}
     * @param (\Closure(BackupStep, int, int): void)|null $onProgress Called as the backup copies the
     *        database, checks the copy, and compresses it, with the step, the bytes done, and the
     *        bytes the step has. With it the copy runs in a child process, {@see BackupCopy}, so its
     *        progress can be read while it runs.
     * @return Result<array<mixed>>
     */
    public function createBackup(?string $name = null, int $jobId = 0, ?\Closure $onProgress = null): Result
    {
        return $this->createBackupInternal($name, 0, $jobId, $onProgress);
    }

    /**
     * @param int $protectedBackupId backup id that the retention prune at the end of
     *                               this call must leave alone (0 = protect nothing).
     *                               Only the pre-restore auto-backup passes one. See
     *                               {@see restoreBackup()}.
     * @param (\Closure(BackupStep, int, int): void)|null $onProgress
     *
     * @return Result<array<mixed>>
     */
    private function createBackupInternal(?string $name, int $protectedBackupId, int $jobId = 0, ?\Closure $onProgress = null): Result
    {
        $this->logger->debug('createBackup: name=' . (LogText::name($name ?? 'auto')), LogCategory::forClass(self::class));
        $db = $this->mainDatabase->getDb();
        $backupDir = $this->getBackupDir();
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0777, true) && !is_dir($backupDir)) {
            return Result::fileSystemFailure('Failed to create backup folder: ' . LogText::path($backupDir) . ': ' . PhpErrorMessage::last('the system gave no reason'))->withCategory(LogCategory::forClass(self::class));
        }

        // Refused before the copy rather than during it. A backup of a real library is
        // gigabytes, and a directory the boot probe could not write is a failure worth
        // having up front, with the reason, rather than after the read.
        $notWritable = $this->directoryWriteAccess->notWritableDetail($backupDir);
        if ($notWritable !== null) {
            return Result::fileSystemFailure(sprintf(
                'The backup folder cannot be written: %s%s No backup can be created until '
                . 'that is fixed. %s, or set a different backup folder in ' . SettingsPath::Backups->value . '.',
                LogText::path($backupDir),
                $notWritable === '' ? '.' : ': ' . $notWritable . '.',
                FolderWriteAdvice::forDetail($notWritable),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        // Before writing a new one, collect any working file an earlier run was killed
        // before it could remove. This is the one sweep the backup directory gets, because
        // retention deletes only files a `system_backups` row points at and an abandoned
        // scratch copy has no row.
        $this->sweepAbandonedScratch($backupDir . '/*' . BackupArchive::SCRATCH_SUFFIX);
        // A restore stopped while it staged left a copy of a whole database beside the live
        // one. A later restore sweeps it too, and the scheduled backup is the one that comes. A
        // copy whose restore still runs is held by that restore's lock, which the sweep reads.
        $livePath = $this->mainDatabase->getDatabasePath();
        if ($livePath !== '') {
            SqliteFileSwap::deleteAbandonedStaging($livePath);
        }
        $workingFolder = $this->workingFolder();
        BackupWorkingFolder::sweepAbandoned($workingFolder);

        // Index anything already in the directory that has no row. The prune at the end of
        // this method keeps the N newest backups, and it counts only what the table knows,
        // so without this a file the database has no memory of is invisible to retention
        // and the directory grows without limit.
        $this->syncBackupIndexWithDisk($db);

        // Asked after the sweeps above free what stopped runs left, and before the row and the copy.
        $noRoom = $this->room->refusal($db, $workingFolder);
        if ($noRoom !== null) {
            return $noRoom;
        }

        // The run holds the backup lock from its row's insert to its last update, so a list or
        // a start in another process reads a `creating` row it finds as a run in flight.
        return $this->runLock->whileRunning(fn(): Result => $this->writeBackup($db, $name, $backupDir, $workingFolder, $protectedBackupId, $jobId, $onProgress));
    }

    /**
     * Writes the row, the copy, and the final update of one backup, under the backup lock.
     *
     * @param (\Closure(BackupStep, int, int): void)|null $onProgress
     * @return Result<array<mixed>>
     */
    private function writeBackup(SqliteConnection $db, ?string $name, string $backupDir, string $workingFolder, int $protectedBackupId, int $jobId, ?\Closure $onProgress): Result
    {
        // Every backup filename carries the app version, in the Sonarr style of
        // `backup_v0.1.0-beta_20260726_153000.db`, so a stray .db file on disk identifies
        // the code that wrote it. AppVersion::full() is filename-safe, which AppVersionTest
        // asserts, so the sanitizer below never mutates the token.
        $versionToken = AppVersion::display();
        $autoName = 'backup_' . $versionToken . '_' . gmdate('Ymd_His');
        $safeName = trim((string) $name);
        if ($safeName === '') {
            $safeName = $autoName;
        }
        $safeName = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $safeName) ?: $autoName;
        if (!str_contains($safeName, $versionToken)) {
            // Custom names get the version appended rather than replaced.
            $safeName .= '_' . $versionToken;
        }
        // The name the row starts with. The backup takes its name only when it lands, so
        // placeUnderFreeName() asks again then. A name another row names is taken too, as a
        // stopped run's row names a file that never landed.
        $backupPath = self::freeBackupPath($backupDir, $safeName, $this->indexedBackupPaths($db) ?? []);

        $configPath = $this->resolveConfigPath();
        $configContent = '';
        if (is_file($configPath)) {
            $configRead = FileRead::contents($configPath, SettingsRegistry::TOOL_OUTPUT_MAX_BYTES)->log($this->resultHandler, __METHOD__);
            if ($configRead->isFailure()) {
                return Result::fileSystemFailure('The backup was not made, because the config file could not be read')->withCause($configRead)->withCategory(LogCategory::forClass(self::class));
            }
            $configContent = $configRead->getValue();
        }
        $settingsResult = $this->appSettingsRepository->listRaw();
        if ($settingsResult->isFailure()) {
            return $settingsResult;
        }

        $settingsJson = Json::encodeStored($settingsResult->getValue());
        if ($settingsJson === null) {
            return Result::invalidJsonFailure('Could not encode backup settings for storage.');
        }

        $backupInsert = $db->prepare(
            'INSERT INTO system_backups
                (backup_name, backup_path, backup_size_bytes, status, metadata_json,
                 config_source_path, config_json, config_settings_json, created_at)
             VALUES
                (:backup_name, :backup_path, 0, :status, :metadata_json,
                 :config_source_path, :config_json, :config_settings_json, :created_at)',
        );
        if ($backupInsert === false) {
            return Result::databaseFailure('Failed to prepare backup metadata insert.')->withCategory(LogCategory::forClass(self::class));
        }

        $now = DbClock::now();
        // app_version and schema_version pin every backup to the code and schema that
        // wrote it. schema_version is the live database's PRAGMA user_version at backup
        // time, and it is diagnostic, because restore reads the file's own header.
        $metadataJson = Json::encodeValue([
            'config_source_path' => $configPath,
            'app_version'        => AppVersion::full(),
            'schema_version'     => (int) $db->querySingle('PRAGMA user_version'),
        ] + ($jobId > 0 ? [BackupEnd::JOB_ID => $jobId] : []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($metadataJson === null) {
            return Result::invalidJsonFailure('Could not encode backup metadata for storage.');
        }

        $backupInsert->bindValue(':backup_name', $safeName, SQLITE3_TEXT);
        $backupInsert->bindValue(':backup_path', $backupPath, SQLITE3_TEXT);
        $backupInsert->bindValue(':status', 'creating', SQLITE3_TEXT);
        $backupInsert->bindValue(':metadata_json', $metadataJson, SQLITE3_TEXT);
        // The config snapshot rides on the backup row, which is one write and is pruned
        // along with the backup rather than orphaned by retention.
        //
        // `config_json` stores the config.json snapshot. What it holds is whatever
        // file {@see resolveConfigPath()} names, which is config.json, the one deployment
        // config this app reads. Naming a file no install has snapshots an empty string
        // and leaves the restore nothing to recover.
        $backupInsert->bindValue(':config_source_path', $configPath, SQLITE3_TEXT);
        $backupInsert->bindValue(':config_json', $configContent, SQLITE3_TEXT);
        $backupInsert->bindValue(':config_settings_json', $settingsJson, SQLITE3_TEXT);
        $backupInsert->bindValue(':created_at', $now, SQLITE3_TEXT);
        if ($this->sqliteRunnerFactory->createStatementRunner($db, $this->logger)->executeWrite($backupInsert, 'BackupService createBackup backup metadata insert') === false) {
            return Result::databaseFailure('Failed to insert backup metadata: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $backupId = (int) $db->lastInsertRowID();

        // The copy is made in a run folder beside the database, where SQLite can lock it, and
        // moves to the backup folder whole once it is checked and compressed. VACUUM INTO a
        // folder on a CIFS share answers "database is locked", and a stop then leaves nothing
        // under a backup's name. See BackupWorkingFolder.
        $run = BackupWorkingFolder::createRun($workingFolder);
        if ($run === null) {
            $this->cleanupFailedBackup($db, $backupId, 'Tabularr could not create the working folder for the copy.');

            return Result::fileSystemFailure('The backup was not made, because its working folder could not be created: ' . LogText::path($workingFolder)
                . ': ' . PhpErrorMessage::last('the system gave no reason'))->withCategory(LogCategory::forClass(self::class));
        }
        $working = $run . '/' . basename($backupPath);

        // VACUUM INTO takes an expression for the file name, so the path is bound rather
        // than escaped into a literal.
        $vacuum = $db->prepare('VACUUM INTO :target');
        if ($vacuum === false) {
            $failure = Result::databaseFailure('Failed to prepare the database backup: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            BackupWorkingFolder::removeRun($run);
            $this->cleanupFailedBackup($db, $backupId, BackupEnd::COPY_FAILED);
            return $failure;
        }
        $vacuum->bindValue(':target', $working, SQLITE3_TEXT);
        // VACUUM INTO fills an empty file it finds, so the copy is never readable by anyone else.
        $this->privateFiles->createEmpty($working);
        // A run that reports its progress copies in a child, whose copy it can measure while
        // VACUUM INTO writes it. Without a caller that asks, or with a child that cannot start,
        // the copy runs here.
        $livePath = $this->mainDatabase->getDatabasePath();
        $child = $onProgress !== null && $livePath !== '' && is_file($livePath)
            ? $this->copier->copy($livePath, $working, static fn(int $done, int $total) => $onProgress(BackupStep::Copy, $done, $total))
            : null;
        if ($child === null) {
            $child = $vacuum->execute() !== false
                ? Result::success()
                : Result::databaseFailure('Failed to create database backup: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $vacuum->close();
        if ($child->isFailure()) {
            BackupWorkingFolder::removeRun($run);
            $this->cleanupFailedBackup($db, $backupId, ReaderMessage::isDiskFull($child) ? BackupEnd::DISK_FULL : BackupEnd::COPY_FAILED);

            return $child;
        }

        // A damaged copy would count toward retention, and the prune below would delete an
        // older, good backup to make room for it. VACUUM INTO above already refuses most
        // damage, so this mostly guards the write to the working disk, and the move below
        // verifies what reaches the backup disk. A check that cannot run,
        // such as on a file another process holds, finds nothing, so the copy is kept unchecked
        // and nothing is pruned after it. The pre-restore safety copy is kept even when damaged,
        // because it is the only copy of what the restore replaces.
        if ($onProgress !== null) {
            $size = (int) (@filesize($working) ?: 0);
            $onProgress(BackupStep::Check, 0, $size);
        }
        $found = $this->integrityCheck->findDamageInFile($working)->log($this->resultHandler, __METHOD__);
        $prune = true;
        if ($found->isFailure()) {
            $this->logger->warning(
                'Kept the backup ' . LogText::path($backupPath) . ' without pruning older ones, because its integrity check could not run: '
                . $found->getMessage(),
                LogCategory::forClass(self::class),
            );
            $prune = false;
        } elseif ($found->getValue() !== []) {
            $detail = 'The integrity check found damage in a backup copy of the main database: ' . implode('; ', $found->getValue());
            $this->damageMarker->record([$this->mainDatabase->getDatabasePath()], $detail);
            if ($protectedBackupId === 0) {
                BackupWorkingFolder::removeRun($run);
                $this->cleanupFailedBackup($db, $backupId, 'The copy failed the integrity check, so the database or its disk may be damaged.');

                return Result::databaseFailure(
                    'The backup was not kept, because its copy of the database failed the integrity check. '
                    . 'The database or the backup disk is damaged, and the older backups were left in place. '
                    . 'Run Optimize Databases to check the database. If the check fails, restore a backup '
                    . 'from ' . SettingsPath::Backups->value . '. ' . $detail,
                )->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
            }
            $prune = false;
        }

        $kept = $this->compressBackupFile($working, $onProgress);
        $placed = $this->placeUnderFreeName($kept, $backupDir, $safeName, $db, $backupId);
        BackupWorkingFolder::removeRun($run);
        if ($placed->isFailure()) {
            $this->cleanupFailedBackup($db, $backupId, ReaderMessage::isDiskFull($placed)
                ? BackupEnd::DISK_FULL
                : 'Tabularr could not move the copy into the backup folder.');

            return Result::fileSystemFailure('The backup could not be moved into the backup folder ' . LogText::path($backupDir) . '. ' . ReaderMessage::of($placed))
                ->withCause($placed)->withCategory(LogCategory::forClass(self::class));
        }
        $backupPath = $placed->getValue();
        $this->privateFiles->restrict($backupPath);
        $compressed = str_ends_with($backupPath, GzipFile::SUFFIX);

        // Size is what the file occupies on disk, so a compressed backup reports its
        // compressed size. That is the number the history table's Size column means and the
        // number a retention decision is judged against.
        $size = is_file($backupPath) ? (int) @filesize($backupPath) : 0;
        // backup_path is re-bound here as well as at insert, because compression renames
        // the file out from under the row and listBackups() drops any row whose recorded
        // path is not a file. A stale `.db` makes the backup vanish from the UI and become
        // unrestorable while sitting intact on disk.
        $update = $db->prepare('UPDATE system_backups SET backup_path = :path, backup_size_bytes = :size, status = :status WHERE id = :id');
        if ($update !== false) {
            $update->bindValue(':path', $backupPath, SQLITE3_TEXT);
            $update->bindValue(':size', $size, SQLITE3_INTEGER);
            $update->bindValue(':status', 'created', SQLITE3_TEXT);
            $update->bindValue(':id', $backupId, SQLITE3_INTEGER);
            $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger)->executeWrite($update, 'BackupService createBackup finalize update');
        } else {
            // The complete file remains a success, and the next settled list heals its row.
            $this->logger->warning('Failed to prepare the backup finalize update: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
        }

        $this->logger->info('Created backup #' . $backupId . ': ' . LogText::path($backupPath), LogCategory::forClass(self::class));

        if ($prune) {
            $this->pruneOldBackups($db, $protectedBackupId);
        }

        return Result::successWithArray([
            'backup_id'         => $backupId,
            'backup_name'       => $safeName,
            'backup_path'       => $backupPath,
            'backup_size_bytes' => $size,
            'compressed'        => $compressed,
            'created_at'        => $now,
        ], 'Backup created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes the row of a failed backup. Its copy never reached the backup folder, and a file
     * there under its name is another backup's.
     */
    /**
     * Keeps the row of a backup that failed, as `failed` with `$reason` and the time it ended in
     * its metadata, so Backup History shows it for a day. The run removed its partial copy, so
     * the row names no file, and {@see StoppedBackups} removes it after the day.
     */
    private function cleanupFailedBackup(SqliteConnection $db, int $backupId, string $reason): void
    {
        $failed = $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger)->execute(
            "UPDATE system_backups
                SET status = :failed, backup_size_bytes = 0,
                    metadata_json = json_set(CASE WHEN json_valid(metadata_json) THEN metadata_json ELSE '{}' END, :reason_key, :reason, :ended_key, :ended)
              WHERE id = :id",
            [
                ':failed'     => [BackupStatus::Failed->value, SQLITE3_TEXT],
                ':reason_key' => ['$.' . BackupEnd::REASON, SQLITE3_TEXT],
                ':reason'     => [$reason, SQLITE3_TEXT],
                ':ended_key'  => ['$.' . BackupEnd::ENDED_AT, SQLITE3_TEXT],
                ':ended'      => [DbClock::now(), SQLITE3_TEXT],
                ':id'         => [$backupId, SQLITE3_INTEGER],
            ],
            'BackupService failed backup row',
            LogCategory::forClass(self::class),
        );
        if ($failed->isFailure()) {
            $this->logger->error('Could not mark the failed backup #' . $backupId . ': ' . $failed->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * The first `<name>.db` in `$backupDir` that is free in both spellings, plain and compressed,
     * with a number after the name when it is taken.
     *
     * A name a row names is taken even with no file there, so no two rows name one file, and
     * retention, which deletes a row's file, never deletes another backup's.
     *
     * @param array<string, true> $named Every path a row names, keyed by {@see PathNormalizer::onDiskKey()}.
     */
    private static function freeBackupPath(string $backupDir, string $safeName, array $named): string
    {
        $taken = static fn(string $path): bool => file_exists($path) || isset($named[PathNormalizer::onDiskKey($path)]);
        $backupPath = $backupDir . '/' . $safeName . '.db';
        for ($counter = 1; $taken($backupPath) || $taken($backupPath . GzipFile::SUFFIX); $counter++) {
            $backupPath = $backupDir . '/' . $safeName . '_' . $counter . '.db';
        }

        return $backupPath;
    }

    /**
     * Moves a whole copy into the backup folder under the first free name, and answers the path.
     *
     * Two backups of one name run side by side, as a scheduled one and one from Settings in the
     * same second do, and the one that lands first takes the name. A move refused because the
     * name was taken meanwhile tries the next one.
     *
     * @param int $backupId The row of the backup that lands, whose own name stays free to it.
     * @return Result<string>
     */
    private function placeUnderFreeName(string $copy, string $backupDir, string $safeName, SqliteConnection $db, int $backupId): Result
    {
        $suffix = str_ends_with($copy, GzipFile::SUFFIX) ? GzipFile::SUFFIX : '';
        for ($attempt = 0; ; $attempt++) {
            $destination = self::freeBackupPath($backupDir, $safeName, $this->indexedBackupPaths($db, $backupId) ?? []) . $suffix;
            $placed = $this->placeInBackupFolder($copy, $destination);
            if ($placed->isSuccess()) {
                return Result::successWithString($destination, 'Placed the backup.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            if ($attempt >= self::PLACE_ATTEMPTS || !file_exists($destination) || !is_file($copy)) {
                return Result::fileSystemFailure(ReaderMessage::of($placed))->withCause($placed)->withCategory(LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Moves a whole copy from the working folder into the backup folder, verified when the two are
     * on different disks. A copy stopped midway is staged in the backup folder's `.tmp/`, which no
     * listing of backups reads, so nothing under a backup's name is ever part of one. The copy is
     * read back whole whatever `transfer.verify_full_hash` says, because the sampled windows of a
     * media move pass a backup with a wrong byte between them, and the copy it came from goes.
     *
     * @return Result<mixed>
     */
    private function placeInBackupFolder(string $copy, string $destination): Result
    {
        return $this->fileTransfer->move($copy, $destination, new TransferOptions(label: 'place-backup', verifyFullHash: true))->log($this->resultHandler, __METHOD__);
    }

    /** The working folder beside the database, or in the backup folder when there is no database file. */
    private function workingFolder(): string
    {
        $livePath = $this->mainDatabase->getDatabasePath();

        return BackupWorkingFolder::besideDatabase($livePath !== '' ? $livePath : $this->getBackupDir() . '/backup.db');
    }

    /**
     * Moves each whole copy a start left in the working folder into the backup folder, where the
     * listing adopts it. One that cannot move stays and is tried again at the next listing.
     */
    private function deliverWaitingCopies(): void
    {
        $workingFolder = $this->workingFolder();
        $copies = BackupWorkingFolder::waitingCopies($workingFolder);
        if ($copies === []) {
            return;
        }
        $backupDir = $this->getBackupDir();
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0777, true) && !is_dir($backupDir)) {
            return;
        }
        foreach ($copies as $copy) {
            $destination = $backupDir . '/' . basename($copy);
            if (file_exists($destination)) {
                $this->logger->warning('A backup made before a restore waits at ' . $copy . ', because ' . $destination . ' is taken.', LogCategory::forClass(self::class));
                continue;
            }
            if ($this->placeInBackupFolder($copy, $destination)->isSuccess()) {
                $this->logger->info('Moved the backup made before a restore to ' . $destination . '.', LogCategory::forClass(self::class));
            }
        }
        BackupWorkingFolder::removeIfEmpty($workingFolder);
    }

    /**
     * Gzips a freshly written backup when `backups.compress` is on, and returns where it now lives.
     *
     * @param (\Closure(BackupStep, int, int): void)|null $onProgress
     */
    private function compressBackupFile(string $backupPath, ?\Closure $onProgress = null): string
    {
        if (!$this->readBoolSetting('backups.compress')) {
            return $backupPath;
        }
        $size = (int) (@filesize($backupPath) ?: 0);

        return BackupArchive::compress(
            $backupPath,
            $this->logger,
            $onProgress !== null ? static fn(int $read) => $onProgress(BackupStep::Compress, $read, $size) : null,
        );
    }

    /**
     * Delete working files matching `$glob` left behind by a run that did not finish.
     *
     * They are the backup directory's half-deflated archives, which are up to the size of the
     * whole database and have no `system_backups` row, so retention cannot reach them and this
     * sweep is the only thing that will. The staging copies a restore builds beside the live
     * database are swept by {@see SqliteFileSwap::deleteAbandonedStaging()}, which reads the lock
     * their restore holds.
     *
     * Only files older than {@see SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS} are
     * touched, which is what makes this safe to call while another backup is in flight.
     */
    private function sweepAbandonedScratch(string $glob): void
    {
        $cutoff = time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS;

        foreach (glob($glob) ?: [] as $path) {
            if (!is_file($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if ($mtime === false || $mtime > $cutoff) {
                continue;
            }
            if (@unlink($path)) {
                $this->logger->debug('Removed abandoned backup working file: ' . LogText::path($path), LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Read a boolean `app_settings` key with a fresh repository read, falling back to the
     * registry default when the row is unset.
     *
     * The repository answers a stored bool as a PHP bool, and a stored off cast to a string is
     * empty, which must not read as unset.
     */
    private function readBoolSetting(string $key): bool
    {
        $result = $this->appSettingsRepository->getByKey($key);
        $row = $result->isFailure() ? [] : $result->getValue();
        $value = $row['value'] ?? null;

        return $value === null || $value === ''
            ? SettingsRegistry::defaultBool($key)
            : Cast::toBool($value);
    }

    /**
     * The newest backup Restore takes, for Restore Latest and the Status page, or null when
     * none finished.
     *
     * @return Result<SystemBackup|null>
     */
    public function latestRestorable(): Result
    {
        $db = $this->mainDatabase->getDb();
        $this->syncBackupIndexWithDisk($db);

        $rows = $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger)->fetchAll(
            'SELECT * FROM system_backups WHERE status = :created ORDER BY created_at DESC, id DESC',
            [':created' => [BackupStatus::Created->value, SQLITE3_TEXT]],
            'BackupService latestRestorable',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure('Could not read the backups: ' . $rows->getMessage())->withCause($rows)->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($rows->getValue() as $row) {
            $decoded = SystemBackup::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isSuccess() && $decoded->getValue()->backupPath !== '' && is_file($decoded->getValue()->backupPath)) {
                return Result::successWithNullableObject($decoded->getValue(), SystemBackup::class, 'The newest finished backup.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::successWithNullableObject(null, SystemBackup::class, 'No backup finished.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Why Restore refuses a row that is not a finished backup, or null for one it takes.
     *
     * @return Result<never>|null
     */
    private static function unfinishedRefusal(SystemBackup $backup): ?Result
    {
        if ($backup->isRestorable()) {
            return null;
        }
        $reason = match (BackupStatus::tryFrom($backup->status)) {
            BackupStatus::Creating => 'This backup is still being written or checked, so it cannot be restored yet.',
            BackupStatus::Stopped => 'This backup stopped before it finished, so it cannot be restored. Restore a backup whose status is Created.',
            BackupStatus::Failed => 'This backup failed, so it has no file to restore. Restore a backup whose status is Created.',
            default => 'This row is not a finished backup, so it cannot be restored. Restore a backup whose status is Created.',
        };

        return Result::invalidArgumentFailure($reason, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The backup a person may download, by its row: a finished one whose file is a backup file in
     * the backup folder and neither of the live databases.
     *
     * A row can come from a restored database, so its path alone never decides which file a
     * download reads, as it never decides which file retention deletes.
     *
     * @return Result<SystemBackup>
     */
    public function downloadableBackup(int $backupId): Result
    {
        if ($backupId < 1) {
            return Result::invalidArgumentFailure('Invalid backup ID.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $db = $this->mainDatabase->getDb();
        $found = $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger)->fetchOne(
            'SELECT * FROM system_backups WHERE id = :id',
            [':id' => [$backupId, SQLITE3_INTEGER]],
            'BackupService downloadableBackup lookup',
        )->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();
        if ($row === null) {
            return Result::fileNotFoundFailure('Backup not found.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $decoded = SystemBackup::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }
        $backup = $decoded->getValue();
        $unfinished = self::unfinishedRefusal($backup);
        if ($unfinished !== null) {
            return $unfinished;
        }
        if ($backup->backupPath === '' || !is_file($backup->backupPath) || !$this->isPrunableBackupFile($backup->backupPath)) {
            return Result::fileNotFoundFailure('The file of this backup is not in the backup folder.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($backup);
    }

    /** @return Result<array<mixed>> */
    public function restoreBackup(int $backupId): Result
    {
        return $this->restoreLock->run(
            fn(): Result => $this->restoreBackupAlone($backupId),
            static fn(): Result => Result::runtimeFailure('Another restore is running, so nothing was changed.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class)),
        );
    }

    /** @return Result<array<mixed>> */
    private function restoreBackupAlone(int $backupId): Result
    {
        $this->logger->debug('restoreBackup: backupId=' . $backupId, LogCategory::forClass(self::class));

        if ($backupId < 1) {
            return Result::invalidArgumentFailure('Invalid backup ID.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }


        // The target is resolved and validated before anything is written. The pre-restore
        // auto-backup below inserts a row, and the retention prune that ends createBackup()
        // deletes from the tail, which can be this backup when the archive sits at
        // `backups.retention_count`. Reading the row first, and handing its id to the prune
        // as protected, is what stops a restore from destroying the file it was asked to
        // restore from.
        $db = $this->mainDatabase->getDb();
        // The page may have drawn this row before a stopped run's row was settled.
        $this->settleRows($db);
        $stmt = $db->prepare('SELECT * FROM system_backups WHERE id = :id LIMIT 1');
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare restore lookup.')->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':id', $backupId, SQLITE3_INTEGER);
        $query = $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger)->executeWrite($stmt, 'BackupService restoreBackup lookup');
        if ($query === false) {
            return Result::databaseFailure('Failed restore lookup: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $row = $query->fetchArray(SQLITE3_ASSOC);
        $query->finalize();
        if ($row === false) {
            return Result::fileNotFoundFailure('Backup not found.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $decoded = SystemBackup::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }
        $backup = $decoded->getValue();
        $unfinished = self::unfinishedRefusal($backup);
        if ($unfinished !== null) {
            return $unfinished;
        }
        if ($backup->backupPath === '' || !is_file($backup->backupPath)) {
            return Result::fileNotFoundFailure('Backup file missing: ' . LogText::path($backup->backupPath), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        // A worker that runs on keeps writing to the database the restore replaces, so what it
        // does after the swap is lost. The app's own update refuses for the same reason.
        $running = $this->runningRefusal();
        if ($running !== null) {
            return $running;
        }

        // A plain `.db` backup is gated here, before anything is staged, because refusing a
        // restore must not first cost a full-size copy of the database. A `.gz` cannot be
        // read as SQLite, so its gate waits until it has been inflated.
        $compressed = str_ends_with($backup->backupPath, GzipFile::SUFFIX);
        if (!$compressed) {
            $refusal = $this->staging->schemaRefusal($backup->backupPath, $backup->backupPath, (int) $db->querySingle('PRAGMA user_version'));
            if ($refusal !== null) {
                return $refusal;
            }
        }

        // The incoming database is built beside the live one and then renamed over it,
        // never copied onto it. See SqliteFileSwap for what a copy costs: a 5.87 GB restore
        // that reported success and left 1 MB behind. Staging beside the database rather
        // than in the backup directory matters for the same reason, because `rename()` works
        // only within one filesystem and `db_backup_dir` is free text that routinely points
        // at another mount.
        //
        // It also saves decompression an extra pass. A `.gz` archive inflates straight to
        // the staging path, so a compressed restore materialises the database once instead
        // of expanding it and then copying the expansion.
        $dbPath = $this->mainDatabase->getDatabasePath();
        if ($dbPath === '') {
            return Result::runtimeFailure('The live database path is unknown; refusing to restore.')->withCategory(LogCategory::forClass(self::class));
        }

        // Collect anything a killed restore stranded beside the database: these files have no
        // `system_backups` row, so retention cannot see them, and each one is the size of the
        // whole database. A copy another restore still holds stays.
        SqliteFileSwap::deleteAbandonedStaging($dbPath);

        $stagingPath = SqliteFileSwap::stagingPath($dbPath);

        try {
            $staged = $this->staging->materialiseSource($backup->backupPath, $stagingPath);
            if ($staged->isFailure()) {
                return $staged;
            }

            if ($compressed) {
                $refusal = $this->staging->schemaRefusal($backup->backupPath, $stagingPath, (int) $db->querySingle('PRAGMA user_version'));
                if ($refusal !== null) {
                    return $refusal;
                }
            }

            // Everything above judged the archive. This judges the file about to become
            // the database, which is not the same thing for a backup nobody here wrote. See
            // BackupStaging::contentRefusal().
            $refusal = $this->staging->contentRefusal($backup->backupPath, $stagingPath);
            if ($refusal !== null) {
                return $refusal;
            }

            return $this->restoreFromStaged($backup, $stagingPath, $dbPath);
        } finally {
            // Held still only where the swap landed and the rest did not finish. Its journal
            // stays, and the next start of any process does the rest.
            SqliteFileSwap::leaveToNextStart($dbPath);
            // A successful swap renamed this away, so this is the failure paths' cleanup.
            // The sidecars go too: a folded-in WAL leaves them beside the staging file,
            // and a `-wal` orphaned next to the live database is the exact hazard
            // SqliteFileSwap exists to prevent.
            foreach (['', '-wal', '-shm'] as $suffix) {
                if (is_file($stagingPath . $suffix)) {
                    @unlink($stagingPath . $suffix);
                }
            }
            // The copy is gone or in place, so this restore stops holding it from the next start.
            SqliteFileSwap::releaseStaging($stagingPath);
        }
    }

    /**
     * Swap the staged database into place, giving Windows the one thing it needs.
     *
     * POSIX renames over open files, which is what lets a restore land without disturbing
     * anybody. Windows refuses. Measured on a Windows 10 host running PHP 8.5, with a
     * SQLite connection open on the target, `rename()` over it, `rename()` of it aside and
     * `unlink()` of it all return false, and the same rename succeeds the moment the
     * connection is closed. So on Windows the first attempt fails and the retry drops this
     * process's own handle, which is the whole problem on a single-process deployment such
     * as the development host or the WinSW service host.
     *
     * The connection is reopened whether or not the retry worked. A failed swap that left
     * it closed recreates the bug this exists to remove, a worker failing every subsequent
     * request with "The SQLite connection is closed".
     *
     * When it still fails, something else holds the file and nothing here can make it let
     * go. The caller reports it, or parks the restore and says nothing, because on Windows that
     * is the normal case. The swap is all or nothing, so a refused restore changes nothing.
     *
     * @param array<string, string> $landing What {@see SqliteFileSwap::swapIntoPlace()} leaves for
     *                                       a start after this process died.
     * @return Result<null>
     */
    private function swapWithWindowsRetry(string $sourcePath, string $dbPath, array $landing): Result
    {
        $swapped = SqliteFileSwap::swapIntoPlace($sourcePath, $dbPath, $landing);
        if ($swapped->isSuccess()) {
            return $swapped;
        }

        $this->logger->verbose(
            'Swap refused with the connection open, so it is released for another try. ' . $swapped->getMessage(),
            LogCategory::forClass(self::class),
        );
        $this->mainDatabase->close();
        $retry = SqliteFileSwap::swapIntoPlace($sourcePath, $dbPath, $landing);
        $this->mainDatabase->reopen();

        return $retry;
    }

    /**
     * Park the incoming database for the next boot and get the app restarted, for when
     * the file cannot be replaced while the app is running.
     *
     * This is the Windows path, and it exists because the retry above is not always
     * enough. Releasing this process's connection does nothing about the scheduler and the
     * task worker, which are separate processes holding their own handles that no closing
     * here can reach. Parking the file and restarting is how the swap gets a moment when
     * nothing holds anything, because {@see SqliteFileSwap::applyPending()} runs in
     * MainDatabase's constructor, before any connection is opened.
     *
     * The backup's settings are parked alongside it and applied by
     * {@see PendingConfigRestore} on the boot that lands the database, never before. A
     * config.json naming libraries the live database does not hold is the same broken
     * half-restore as a database holding rows for libraries config.json does not name.
     *
     * What each connection served before the restore is parked with them, because the boot
     * that applies the settings reads tables that already agree with them. A backup with no
     * settings parks neither, so that boot compares nothing.
     *
     * An older parked restore stays whole until this one is parked, and no restore lands with
     * another's settings, or without its own. {@see SqliteFileSwap::park()} says how.
     *
     * @param string $configSnapshot the backup's config file bytes, or '' when it carried none
     * @param string $servingJson what each connection serves now, or '' for a backup with no settings
     * @param string $reportJson the post-restore report, or '' when it could not be encoded
     * @return Result<bool> Whether a restart was arranged; failure means the restore
     *                      could not even be parked, and nothing was changed.
     */
    private function deferToNextBoot(string $sourcePath, string $dbPath, string $configSnapshot, string $servingJson, string $reportJson): Result
    {
        // None of these is part of the success condition: losing the settings costs the user a
        // retype, losing the database costs them the library.
        $parked = SqliteFileSwap::park($sourcePath, $dbPath, [
            SqliteFileSwap::PENDING_CONFIG_SUFFIX  => $configSnapshot,
            SqliteFileSwap::PENDING_SERVING_SUFFIX => $servingJson,
            SqliteFileSwap::PENDING_REPORT_SUFFIX  => $reportJson,
        ])->log($this->resultHandler, __METHOD__);
        if ($parked->isFailure()) {
            return Result::fileSystemFailure(
                'The database is in use and the backup could not be staged for the next start ('
                . ReaderMessage::of($parked) . '). The current database is intact. Nothing changes.',
            )->withCause($parked)->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($parked->getValue() as $suffix) {
            $this->logger->warning(match ($suffix) {
                SqliteFileSwap::PENDING_CONFIG_SUFFIX => 'The restored database is staged, but its settings could not be parked '
                    . 'with it. Libraries and connections keep their current configuration.',
                SqliteFileSwap::PENDING_SERVING_SUFFIX => 'The restored database is staged, but what each connection served before could '
                    . 'not be parked with it. A connection the restore turns on starts unfilled only '
                    . 'where its restored settings differ from its restored row.',
                default => 'The restore is staged, but its report could not be parked with it. The '
                    . 'confirmation dialog will not appear after the restart.',
            }, LogCategory::forClass(self::class));
        }

        if (!LifecycleSupervision::isSupervised()) {
            $this->logger->warning(
                'The restore waits and is applied the next time Tabularr starts. Tabularr cannot restart '
                . 'itself here, because it was started without a supervisor (' . LifecycleSupervision::SUPERVISED_ENV
                . ' is not set), so restart it the way it was started.',
                LogCategory::forClass(self::class),
            );

            return Result::successWithBool(false, 'The restore waits for the next start of Tabularr.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }

        $declared = $this->powerIntentFile->declareIntent(PowerAction::Restart)->log($this->resultHandler, __METHOD__);
        if ($declared->isFailure()) {
            return Result::successWithBool(false, 'The restore waits for the next start of Tabularr.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithBool(true, 'The restore waits for the next start, and Tabularr is restarting now to apply it.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The restore proper, against a database already materialised and gated at
     * `$sourcePath`.
     *
     * It is split out from {@see restoreBackup()} so the staging file is released on every
     * exit path, the failed-auto-backup return included, without indenting the whole body
     * under a `finally`.
     *
     * @return Result<array<mixed>>
     */
    private function restoreFromStaged(SystemBackup $backup, string $sourcePath, string $dbPath): Result
    {
        $backupId = $backup->id;

        // Auto-backup before restore if setting enabled. Everything above has already
        // proven the restore can go ahead, so this never runs for a doomed restore.
        //
        // Its NAME is kept, not just its success: this snapshot is the reason the whole
        // operation appears to take twice as long as it should (it VACUUMs and gzips the
        // entire outgoing database first), and nothing has ever told the user it happened.
        // It goes into the report, where it reads as the safety net it is rather than as a
        // mysterious extra backup. See docs/DATABASE_RESTORE.md.
        $safetyBackupName = '';
        if ($this->readBoolSetting('backups.auto_backup_before_restore')) {
            $createBackupResult = $this
                ->createBackupInternal('pre_restore_' . AppVersion::display() . '_' . gmdate('Ymd_His'), $backupId)
                ->log($this->resultHandler, __METHOD__);
            if ($createBackupResult->isFailure()) {
                return Result::runtimeFailure(
                    'The backup before the restore failed, so nothing was restored. '
                    . ReaderMessage::of($createBackupResult)
                    . ' To restore without that backup, turn off Backup Before Restore in ' . SettingsPath::Backups->value . '.',
                )->withCause($createBackupResult)->withCategory(LogCategory::forClass(self::class));
            }
            $safetyBackupName = Cast::toString($createBackupResult->getValue()['backup_name'] ?? '');
        }

        // The backup above can take minutes, and a schedule may have started a task meanwhile.
        $running = $this->runningRefusal();
        if ($running !== null) {
            return $running;
        }

        // Every run that waited when the backup was made ends before the file can be read, and
        // no id this database or runtime.db gave out is issued again. See RestoreSettlement.
        $floors = RestoreSettlement::floorsOf($this->mainDatabase->getDb())->log($this->resultHandler, __METHOD__);
        $settled = $floors->isSuccess()
            ? RestoreSettlement::settle($sourcePath, $floors->getValue())->log($this->resultHandler, __METHOD__)
            : $floors;
        if ($settled->isFailure()) {
            return Result::runtimeFailure(
                'The tasks waiting in the backup could not be ended, so nothing was restored. ' . ReaderMessage::of($settled),
            )->withCause($settled)->withCategory(LogCategory::forClass(self::class));
        }
        $settledNotes = RestoreSettlement::endedRunsNotes(Cast::toInt($settled->getValue()));

        // Read the config snapshot off the staged file, before the swap. It is the same
        // bytes either way, and reading it here keeps this method from opening the live
        // path, the one file in this operation that other processes hold open. The live
        // config file is never overwritten. See {@see recoverConfigSnapshot()} for where a
        // differing snapshot lands instead.
        $restoredDb = new SqliteConnection($sourcePath);
        $configSnapshot = $this->readRestoredConfigSnapshot($restoredDb, $backupId);
        $this->markRestoredBackupCreated($restoredDb, $backup);
        $restoredDb->close();
        $recoveredConfigPath = $this->recoverConfigSnapshot($configSnapshot);

        // What each connection serves now, read before the swap replaces the tables it is
        // read from. The restored tables already agree with the restored settings, so a
        // snapshot taken after the swap would never see a connection the restore turns on.
        //
        // A backup that carried no settings keeps config.json, and with it what each
        // connection serves, so nothing is read and nothing is compared. The restored
        // `connections` table holds the backup's rows until ConfigRestoreSection syncs it to
        // config.json, and a compare would start a connection config.json has switched off.
        $bringsSettings = ConfigRestoreSection::brings($configSnapshot);
        $servingBefore = $bringsSettings ? $this->connectionServing->beforeSave() : null;
        $servingJson = $bringsSettings
            ? (Json::encodeValue($servingBefore === null ? null : array_map(static fn(ServedConnection $served): array => $served->toArray(), $servingBefore)) ?? '')
            : '';
        $reportJson = $this->pendingRestoreReportJson($backup, $safetyBackupName, $recoveredConfigPath, $settledNotes);

        // The live connection is not closed here.
        //
        // Closing it is half of what made this operation destructive. In FrankenPHP worker
        // mode MainDatabase is a singleton on a process that never dies, and every
        // repository captured its `SqliteConnection` in its own constructor, so closing it
        // left the whole worker holding a closed connection and failing every subsequent
        // request with "The SQLite connection is closed" for as long as the process lived.
        // It also bought nothing, because the other
        // worker threads and the scheduler kept their connections open, so the close never
        // made this the last one, never checkpointed the WAL and never made the file safe
        // to overwrite.
        //
        // A rename does not need the file closed. A connection that predates it keeps
        // reading the database it opened, harmlessly, until the epoch bump below reaches
        // it.
        // A power cut before everything below is done leaves the swap's journal, and the next
        // start applies the same three files a parked restore brings.
        $swapped = $this->swapWithWindowsRetry($sourcePath, $dbPath, [
            SqliteFileSwap::APPLICABLE_CONFIG_SUFFIX  => $configSnapshot,
            SqliteFileSwap::APPLICABLE_SERVING_SUFFIX => $servingJson,
            SqliteFileSwap::APPLICABLE_REPORT_SUFFIX  => $reportJson,
        ]);
        if ($swapped->isFailure()) {
            // Something outside this process holds the file (on Windows, that is the
            // scheduler or a task worker). Park the incoming database and let a boot with
            // nothing open apply it.
            //
            // The settings are parked with it and applied once that swap lands. See
            // SqliteFileSwap::park() and PendingConfigRestore. Writing
            // config.json now points this installation's libraries at a database that is
            // still the pre-restore one, which is the mismatch this exists to end, only
            // backwards.
            //
            // The report is parked rather than stored, because it says the restore landed
            // and on this path nothing has landed yet. SqliteFileSwap::applyPending()
            // promotes it on the boot that performs the swap, and PendingRestoreReport
            // turns it into the dialog, which is the same two-name handshake the config
            // snapshot beside it uses.
            $deferred = $this->deferToNextBoot($sourcePath, $dbPath, $configSnapshot, $servingJson, $reportJson);
            // The refusal logs at verbose on Windows, where it is the normal case and the parked
            // restore is the outcome. One that left a file out of place is an error everywhere.
            $swapped->log($this->resultHandler, __METHOD__);
            if ($deferred->isFailure()) {
                return $deferred;
            }

            return Result::successWithArray(
                [
                    'restored_backup_id'    => $backupId,
                    'database_path'         => $dbPath,
                    'config_recovered_path' => $recoveredConfigPath,
                    'restarting'            => $deferred->getValue(),
                    'deferred'              => true,
                ],
                $deferred->getValue()
                ? 'The database is in use, so the restore waits for Tabularr to restart. Tabularr is restarting now to apply it.'
                : 'The database is in use, so the restore waits. It is applied the next time Tabularr starts.',
                LogLevel::Info,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // A restore still parked for the next start is superseded by the one that just landed,
        // or the next start would put it in place over this one.
        $superseded = SqliteFileSwap::discardPending($dbPath);

        // Everything below is what makes the restore take effect.
        //
        // This process reopens first, and without the epoch. `reopenIfReplaced()` is the
        // obvious call and the wrong one, because it reopens on an epoch mismatch and the
        // epoch is not bumped until the end of this method, for the reason given there. An
        // unconditional close and reopen pair needs no epoch, is the same operation the
        // Windows retry above performs, and puts this process on the restored file while
        // every other holder still reads the ghost. That asymmetry is the isolation the
        // realign below depends on.
        //
        // It is a pair rather than `reopen()` alone, because `SqliteConnection::open()` throws
        // on a connection that is still open, and the close is also what sweeps the
        // prepared-statement caches that would otherwise throw for the rest of this request.
        $swapped->log($this->resultHandler, __METHOD__);
        $this->mainDatabase->close();
        if (!$this->mainDatabase->reopen()) {
            // The file is in place, so the other processes are told of it all the same.
            $this->databaseEpoch->bump()->log($this->resultHandler, __METHOD__);
            // The journal stays, so the next start applies the settings.

            return Result::databaseFailure(
                'The backup is in place, but Tabularr could not open it. Restart Tabularr to load it.',
            )->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
        }
        $this->versionedCache->beginRequest();

        // The main database a damage report described is gone. A report that also named
        // runtime.db keeps it, because a backup holds no runtime.db and the damage may be there.
        $this->damageMarker->forget($this->mainDatabase->getDatabasePath());

        // The restored ledger of due times needs realigning.
        //
        // `schedules.next_due_at` came back with the database, so every row holds the due
        // time it had when the backup was taken, and all of them are in the past. The
        // scheduler catches up on overdue rows within 30 seconds, which is right after an
        // outage and wrong after a restore, because nothing was missed and the ledger was
        // replaced. Left alone it means a full library scan and a full database backup
        // begin a minute after every restore, which is what production reported. See
        // ScheduleRealigner.
        //
        // This runs before the epoch bump, which is why the bump moved to the end of this
        // method. The bump is what makes every other holder reopen onto the restored file,
        // and a scheduler tick landing between the bump and this call reads the ledger in
        // the overdue state this exists to prevent and fires the storm anyway. Realigning
        // while this process is the only one on the restored file closes that window rather
        // than narrowing it, because the overdue ledger is never visible to anything that
        // could act on it.
        /** @var list<string> $notes */
        $notes = $settledNotes;
        if (!$superseded) {
            $notes[] = 'An earlier restore still waits for the next start and would replace this one. Delete '
                . SqliteFileSwap::pendingPath($dbPath) . ' before Tabularr starts again.';
        }
        $realigned = $this->scheduleRealigner->realignOverdue()->log($this->resultHandler, __METHOD__);
        if ($realigned->isFailure()) {
            $notes[] = 'Scheduled tasks could not be realigned after the restore, so one run of each may '
                . 'start shortly.';
        }

        // A backup from an older version is at an older schema, and saving its connections and
        // libraries writes tables in today's shape, so a save here fails on the first column the
        // older version did not have. Its settings and its report are left to the start that
        // updates it instead. The swap's record stays, the migration runner lands them beside the
        // database as a start after a power cut does, and PendingConfigRestore and
        // PendingRestoreReport apply them once the migrator has run.
        if ($this->pendingSchemaMigration->isPending()) {
            return $this->handOffToTheMigration($backup, $dbPath, $recoveredConfigPath, $bringsSettings, $notes);
        }

        // The other half of the installation follows.
        //
        // Libraries and connections live in config.json rather than in the database, so the
        // swap above restores a library's contents against whatever library definitions
        // this machine has now. Production reported the right rows, the wrong libraries and
        // no way back to the old ones short of retyping them.
        //
        // This runs after the reopen, because applying settings writes the `libraries` and
        // `connections` tables too and before the reopen those writes land in the database
        // that was just replaced. It is never fatal. See ConfigRestoreSection::apply().
        $configApplied = $this->configRestoreSection->apply($configSnapshot, $notes)
            ->log($this->resultHandler, __METHOD__);
        // As a settings page save does, each connection the restore made serve a library
        // starts it unfilled, and one that serves its first library queues its Update. The sync
        // turned on or off each connection the restored table held otherwise than config.json, and
        // the files it left waiting are dated and the titles merged either way.
        if ($bringsSettings) {
            $this->connectionServing->afterSave($servingBefore);
        } else {
            $this->connectionServing->queueConnectionUseRuns();
        }
        $configSummary = $configApplied->isSuccess()
            ? $configApplied->getValue()
            : ['libraries' => 0, 'connections' => 0, 'global' => 0, 'keys' => 0];

        // Only now is every other holder told.
        //
        // The swap alone changes a directory entry. Nothing holding the old file open
        // notices, and there are always several such holders: both FrankenPHP worker
        // threads, the scheduler, the watcher and a task worker mid-drain. Bumping the
        // epoch is how each of them finds out, at its own next unit-of-work boundary, via
        // MainDatabase::reopenIfReplaced().
        //
        // The bump comes last so that what they find is a database whose schedule ledger is
        // already realigned. Holding it back costs those processes a few more milliseconds
        // reading the ghost, and anything they write there is lost, which was already true
        // from the moment of the rename. Their next unit-of-work boundary, up to 30 s for
        // the scheduler and a whole job for a worker, dominates this delay.
        $bumped = $this->databaseEpoch->bump()->log($this->resultHandler, __METHOD__);
        if ($bumped->isFailure()) {
            // The restored file is in place and this process is already on it, so this is
            // not a failed restore. Every other process still reads the database it replaced
            // until the app restarts, so the report notes say so, and the report survives the
            // page reload where a failure message would not.
            $notes[] = 'The database is restored to disk, but Tabularr could not be told '
                . 'to reopen it (' . ReaderMessage::of($bumped) . '). Restart Tabularr to load it.';
        }

        // Adopt the epoch just written. The close and reopen above took this process onto
        // the restored file already, so this reopens the same path a second time. It is
        // cheap, and it keeps `openedEpoch` in step so the next request does not do it.
        $this->mainDatabase->reopenIfReplaced();

        // The response that carries all of this is about to be discarded by `HX-Refresh`,
        // so the report is written where the reloaded page can find it. It is never part of
        // the success condition, because a restore that landed is a restore that landed.
        $this->restoreReportService->store(new RestoreOutcome(
            backupId           : $backupId,
            backupName         : $backup->backupName,
            backupTakenAt      : $backup->createdAt,
            restoredAt         : DbClock::now(),
            safetyBackupName   : $safetyBackupName,
            schedulesRealigned : $realigned->isSuccess() ? $realigned->getValue() : [],
            migrating          : false,
            deferred           : false,
            configRecoveredPath: $recoveredConfigPath ?? '',
            notes              : $notes,
        ))->log($this->resultHandler, __METHOD__);
        SqliteFileSwap::finishInPlace($dbPath);

        return Result::successWithArray(
            [
                'restored_backup_id'    => $backupId,
                'database_path'         => $dbPath,
                'config_recovered_path' => $recoveredConfigPath,
                'migrating'             => false,
                'libraries'             => $configSummary['libraries'],
                'connections'           => $configSummary['connections'],
                'notes'                 => $notes,
            ],
            'Restore applied.',
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Ends a restore of a backup from an older version, whose database the migration runner updates.
     *
     * The schedules were realigned by the caller, so no other process reads them overdue once the
     * epoch tells it to reopen. The swap's record is let go before the runner starts, because the
     * runner is the next start and lands what the record holds. A migration that cannot start
     * leaves the record too, and the start that does update the database applies the settings.
     *
     * @param list<string> $notes
     * @return Result<array<mixed>>
     */
    private function handOffToTheMigration(SystemBackup $backup, string $dbPath, ?string $recoveredConfigPath, bool $bringsSettings, array $notes): Result
    {
        $backupId = $backup->id;
        if ($bringsSettings) {
            $notes[] = 'The libraries and connections in the backup are applied when the database has been updated.';
        }
        $bumped = $this->databaseEpoch->bump()->log($this->resultHandler, __METHOD__);
        if ($bumped->isFailure()) {
            $notes[] = 'The database is restored to disk, but Tabularr could not be told '
                . 'to reopen it (' . ReaderMessage::of($bumped) . '). Restart Tabularr to load it.';
        }
        $this->mainDatabase->reopenIfReplaced();
        SqliteFileSwap::leaveToNextStart($dbPath);

        // SchemaMigrator runs at boot, and a boot no longer happens here. The coordinator
        // announces the migration, which closes MigrationGate across the whole app on the next
        // request, and hands the work to a detached runner, so a migration of several minutes
        // does not run inside this request.
        $this->logger->verbose('Restored database is behind the current schema; handing off to the migration runner.', LogCategory::forClass(self::class));
        // The backup it was restored from is the backup of what the update changes, so the update makes no copy of its own.
        $this->pendingSchemaMigration->handOff($backup->backupPath);

        return Result::successWithArray(
            [
                'restored_backup_id'    => $backupId,
                'database_path'         => $dbPath,
                'config_recovered_path' => $recoveredConfigPath,
                'migrating'             => true,
                'libraries'             => 0,
                'connections'           => 0,
                'notes'                 => $notes,
            ],
            'Restore applied; the restored database is being migrated to the current schema.',
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks the backup's own row in the database it brings back as created, at the file it was
     * restored from. A copy holds its own row as it froze it, at `creating` and under the name
     * before compression, and the restore has already checked the file. Left as it was, the
     * next list read the whole file through again before it showed the row with Restore.
     */
    private function markRestoredBackupCreated(SqliteConnection $restoredDb, SystemBackup $backup): void
    {
        $plain = str_ends_with($backup->backupPath, GzipFile::SUFFIX)
            ? substr($backup->backupPath, 0, -strlen(GzipFile::SUFFIX))
            : $backup->backupPath;
        $size = @filesize($backup->backupPath);
        if (!$this->restoredTableHasColumn($restoredDb, 'system_backups', 'status')) {
            return;
        }
        $marked = $this->sqliteRunnerFactory->createStatementRunner($restoredDb, $this->logger)->execute(
            'UPDATE system_backups SET status = :created, backup_path = :path, backup_size_bytes = :size
             WHERE status = :creating AND backup_path IN (:path, :plain)',
            [
                ':created'  => [BackupStatus::Created->value, SQLITE3_TEXT],
                ':creating' => [BackupStatus::Creating->value, SQLITE3_TEXT],
                ':path'     => [$backup->backupPath, SQLITE3_TEXT],
                ':plain'    => [$plain, SQLITE3_TEXT],
                ':size'     => [$size === false ? 0 : $size, SQLITE3_INTEGER],
            ],
            'BackupService markRestoredBackupCreated',
            LogCategory::forClass(self::class),
        );
        if ($marked->isFailure()) {
            $this->logger->notice('The restored backup\'s own row stays as its copy froze it, and the next list settles it: ' . $marked->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /**
     * Why a restore may not begin now, or null.
     *
     * A task that runs on writes to the database the restore replaces, and on Linux and macOS a
     * worker keeps that file open until its run ends, so everything it records after the swap
     * is lost. Not knowing whether one runs refuses too.
     *
     * @return Result<never>|null
     */
    private function runningRefusal(): ?Result
    {
        $running = $this->runningTasks->runningLabels()->log($this->resultHandler, __METHOD__);
        if ($running->isFailure()) {
            return Result::databaseFailure(
                'Could not check whether tasks are running, so nothing was restored. Try again in a moment.',
                LogLevel::Warning,
            )->withFailureReason(MessageAudience::Reader)->withCause($running)->withCategory(LogCategory::forClass(self::class));
        }
        /** @var list<string> $labels */
        $labels = $running->getValue();
        if ($labels === []) {
            return null;
        }

        return Result::commandFailure(sprintf(
            '%s running, so nothing was restored. A task that runs during a restore loses what it does. '
            . 'Let it finish, or stop it, and restore again.',
            $this->runningTasks->describe($labels),
        ), LogLevel::Warning)->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The post-restore report of a deferred restore, to park beside the database it belongs to.
     *
     * Everything the report can know at this point is known: which backup, when it was
     * taken and whether a safety snapshot was made first. What it cannot know, the
     * schedules to realign, the settings notes and the row counts, belongs to the far side
     * of a swap that has not happened yet, and {@see PendingRestoreReport} fills those in
     * on the boot that performs it.
     *
     * Every step is best effort. A report that could not be parked costs the user a dialog,
     * and the status banner has already told them the restore is staged.
     */
    /** @param list<string> $notes */
    private function pendingRestoreReportJson(SystemBackup $backup, string $safetyBackupName, ?string $recoveredConfigPath, array $notes): string
    {
        $outcome = new RestoreOutcome(
            backupId           : $backup->id,
            backupName         : $backup->backupName,
            backupTakenAt      : $backup->createdAt,
            restoredAt         : DbClock::now(),
            safetyBackupName   : $safetyBackupName,
            schedulesRealigned : [],
            migrating          : false,
            deferred           : true,
            configRecoveredPath: $recoveredConfigPath ?? '',
            notes              : $notes,
        );

        $json = Json::encodeValue($outcome->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === null) {
            Result::invalidJsonFailure('Could not encode the staged restore report for storage.')->log($this->resultHandler, __METHOD__);
        }

        return $json ?? '';
    }

    /**
     * Read the config snapshot out of a just-restored backup file, under whichever column
     * name that file carries.
     *
     * Both names are read for as long as a backup below V89 can be restored. The column is
     * `config_json` from V89 and `config_ini` before it. The restore reads the file before
     * SchemaMigrator brings it forward, so the new name is not there yet. A file below
     * {@see SchemaMigrator::MIN_SUPPORTED_VERSION} never gets here, because
     * {@see BackupStaging::schemaRefusal()} refuses it.
     *
     * The id is matched first and the file's newest snapshot is the fallback. Those are the
     * same row for a backup this installation created, because a backup inserts its own row
     * and only then VACUUMs, so it is the last one inside its own file. They part company
     * for a backup adopted from disk, whose local id was assigned here and means nothing
     * inside the file. Matching on id alone recovers no config for the backups that need it
     * most, the ones restored onto an installation that has lost its database.
     *
     * The settings half is not read back. A snapshot has two parts, the config file and the
     * `app_settings` rows in `config_settings_json`. Only the file is recovered here, because the rows are already in
     * the file being restored: `app_settings` lives in `tabularr.db`, so the swap two
     * steps below restores them verbatim. Rebuilding a config file out of them writes a
     * `key = value` listing of preferences that no loader reads.
     *
     * {@see createBackupInternal()} keeps writing the column, because it is the archive's
     * own record of the settings at backup time, readable long after the rows have moved
     * on.
     *
     * @return string the config file's contents at backup time, '' when the archive has none
     */
    private function readRestoredConfigSnapshot(SqliteConnection $restoredDb, int $backupId): string
    {
        $column = match (true) {
            $this->restoredTableHasColumn($restoredDb, 'system_backups', 'config_json') => 'config_json',
            $this->restoredTableHasColumn($restoredDb, 'system_backups', 'config_ini') => 'config_ini',
            default => null,
        };
        if ($column === null) {
            return '';
        }

        $select = 'SELECT ' . $column . ' AS config_text FROM system_backups ';
        $row = $this->fetchRestoredRow($restoredDb, $select . 'WHERE id = ' . $backupId . ' LIMIT 1')
            ?? $this->fetchRestoredRow($restoredDb, $select . 'ORDER BY id DESC LIMIT 1');

        return $row === null ? '' : Cast::toString($row['config_text'] ?? '');
    }

    /** @return array<string, mixed>|null */
    private function fetchRestoredRow(SqliteConnection $restoredDb, string $sql): ?array
    {
        /* sql-identifier: both callers build the statement from this class's own literals and an integer id */
        $query = $restoredDb->query($sql);
        if ($query === false) {
            return null;
        }
        $row = $query->fetchArray(SQLITE3_ASSOC);
        $query->finalize();

        return is_array($row) ? $row : null;
    }

    private function restoredTableHasColumn(SqliteConnection $restoredDb, string $table, string $column): bool
    {
        $result = $restoredDb->query('PRAGMA table_info(' . SqlIdentifier::quote($table) . ')');
        if ($result === false) {
            return false;
        }
        $found = false;
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            if (Cast::toString($row['name'] ?? '') === $column) {
                $found = true;
                break;
            }
        }
        $result->finalize();

        return $found;
    }

    /**
     * @param int $protectedBackupId backup id to keep regardless of retention (0 = none).
     *                               A backup that is mid-restore is off limits: the prune
     *                               unlinks the .db FILE, so pruning the restore source
     *                               destroys it permanently rather than merely ageing it out.
     */
    private function pruneOldBackups(SqliteConnection $db, int $protectedBackupId = 0): void
    {
        $retentionResult = $this->appSettingsRepository->getByKey('backups.retention_count')
            ->log($this->resultHandler, __METHOD__);
        if ($retentionResult->isFailure()) {
            // The setting is the only thing bounding how many backups this deletes. Read
            // through to the registry default it would keep 4 of an archive the user may
            // have set to 100, and the files are unlinked. The next backup prunes.
            $this->logger->error(
                'Keeping every backup: the retention count could not be read, and pruning to a'
                . ' default nobody chose deletes backup files. Error: ' . $retentionResult->getMessage(),
                LogCategory::forClass(self::class),
            );

            return;
        }

        $retentionRow = $retentionResult->getValue();
        $retentionCount = Cast::toInt($retentionRow['value'] ?? SettingsRegistry::defaultInt('backups.retention_count'));
        if ($retentionCount < 1) {
            return; // 0 = unlimited
        }

        // Same ordering as listBackups(): retention keeps the N NEWEST backups, and for a
        // row adopted from disk the id is discovery order, not age. Pruning by id would
        // delete a backup taken this morning in favor of one from last year, purely
        // because the old file was the one found first.
        //
        // A row whose file is gone is not a backup, so it takes no place among the N. Counted,
        // a file deleted by hand makes retention delete an older backup in its place.
        $stmt = $db->prepare(
            'SELECT id, backup_path, status, metadata_json FROM system_backups ORDER BY created_at DESC, id DESC',
        );
        if ($stmt === false) {
            $this->logger->error('pruneOldBackups: failed to prepare query.', LogCategory::forClass(self::class));
            return;
        }
        $result = $stmt->execute();
        if ($result === false) {
            return;
        }

        $toDelete = [];
        $kept = 0;
        /** @var list<SystemBackup> $counted The rows that take a place among the N, newest first. */
        $counted = [];
        // Every file a row that stays names. Two rows can name one file, as a restored
        // database's rows can, and the file goes only with the last of them.
        /** @var array<string, true> $staying */
        $staying = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $decoded = SystemBackup::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                $staying[PathNormalizer::onDiskKey(Cast::toString($row['backup_path'] ?? ''))] = true;
                continue;
            }
            $backup = $decoded->getValue();
            // A run in another process may still own a `creating` row. One whose run is gone
            // was settled before this, so it no longer reads `creating`.
            if (self::isUnjudged($backup) || $backup->status === BackupStatus::Creating->value) {
                $staying[PathNormalizer::onDiskKey($backup->backupPath)] = true;
                continue;
            }
            // A backup that was stopped or that failed has no file, so it takes no place among the
            // N, and its row goes a day after it ended, which StoppedBackups does. A stopped row
            // that names the half file an earlier version left is pruned below, with its file.
            if ((BackupStatus::tryFrom($backup->status)?->endedWithoutBackup() ?? false)
                && ($backup->backupPath === '' || !is_file($backup->backupPath))) {
                continue;
            }
            // A file retention may not delete takes no place among the N either, so a row that
            // names one pushes no real backup out. Its row stays, and so does the file.
            if ($backup->backupPath !== '' && is_file($backup->backupPath) && !$this->isPrunableBackupFile($backup->backupPath)) {
                $this->logger->verbose('Retention leaves backup #' . $backup->id . ' alone, because its file is not a backup in the backup folder: ' . LogText::path($backup->backupPath), LogCategory::forClass(self::class));
                continue;
            }
            // A file Restore would refuse is no backup to count, and counted it pushes a good one
            // out. It stays, because a backup from a newer version is good again after an update,
            // and the file may be one a person put there.
            $refusal = $backup->isRestorable() && is_file($backup->backupPath) ? $this->fileProbe->versionRefusal($backup->backupPath) : null;
            if ($refusal !== null) {
                $staying[PathNormalizer::onDiskKey($backup->backupPath)] = true;
                $this->logger->verbose('Retention does not count backup #' . $backup->id . ', because Restore would refuse it: ' . $refusal . ': ' . LogText::path($backup->backupPath), LogCategory::forClass(self::class));
                continue;
            }
            $counted[] = $backup;
        }
        $result->finalize();

        // The newest backup an update made before it changed the database is the one an older
        // version offers to restore, so it stays outside the count until the next update's
        // backup replaces it, and then counts like any other backup.
        $keptUpdateBackup = self::newestUpdateBackup($counted);
        foreach ($counted as $backup) {
            if ($backup === $keptUpdateBackup) {
                $staying[PathNormalizer::onDiskKey($backup->backupPath)] = true;
                $this->logger->verbose('Retention keeps backup #' . $backup->id . ' outside the count, because it is the newest backup made before an update: ' . LogText::path($backup->backupPath), LogCategory::forClass(self::class));
                continue;
            }
            // A stopped backup is no backup either, so it pushes no whole one out. It goes once
            // the newest whole ones fill the count.
            if ($kept >= $retentionCount) {
                $toDelete[] = $backup;
                if ($protectedBackupId > 0 && $backup->id === $protectedBackupId) {
                    $staying[PathNormalizer::onDiskKey($backup->backupPath)] = true;
                }
                continue;
            }
            $staying[PathNormalizer::onDiskKey($backup->backupPath)] = true;
            if ($backup->isRestorable() && $backup->backupPath !== '' && is_file($backup->backupPath)) {
                $kept++;
            }
        }

        foreach ($toDelete as $backup) {
            if ($backup->id < 1) {
                continue;
            }
            if ($protectedBackupId > 0 && $backup->id === $protectedBackupId) {
                // The pre-restore auto-backup is what pushed this row past retention.
                // Holding one row over the limit for the duration of the restore is the
                // right trade; the next createBackup() prunes it normally.
                $this->logger->verbose('Keeping backup #' . $backup->id . ' because it is the restore target.', LogCategory::forClass(self::class));
                continue;
            }
            // A file a row that stays names is that row's backup, so only this row goes.
            if ($backup->backupPath !== '' && is_file($backup->backupPath) && !isset($staying[PathNormalizer::onDiskKey($backup->backupPath)])) {
                @unlink($backup->backupPath);
            }
            $del = $db->prepare('DELETE FROM system_backups WHERE id = :id');
            if ($del !== false) {
                $del->bindValue(':id', $backup->id, SQLITE3_INTEGER);
                $del->execute();
            }
            $this->logger->info('Pruned old backup #' . $backup->id . ': ' . LogText::path($backup->backupPath), LogCategory::forClass(self::class));
        }
    }

    /**
     * The backup an update made that an older version offers to restore, which is the newest by
     * the date in its name, as {@see \App\Backup\Recovery\NewerDataRestore::offer()} reads it. The
     * row's date does not decide, because the row of a backup made with a name given by hand is
     * dated when it was made, so one named like an update's backup with an older date in its name
     * would take the kept place. Of two with the same date in their names, the newer row is kept.
     *
     * @param list<SystemBackup> $backups Newest row first.
     */
    private static function newestUpdateBackup(array $backups): ?SystemBackup
    {
        $newest = null;
        $newestMadeAt = 0;
        foreach ($backups as $backup) {
            $name = PreUpdateBackupName::parse(basename($backup->backupPath));
            if ($name === null || !$backup->isRestorable() || !is_file($backup->backupPath)) {
                continue;
            }
            if ($newest === null || $name->madeAt > $newestMadeAt) {
                $newest = $backup;
                $newestMadeAt = $name->madeAt;
            }
        }

        return $newest;
    }

    /**
     * Whether retention may delete the file a row names, which is a `.db` or `.db.gz` directly
     * in the backup folder and neither of the live databases. A row can come from a restored
     * database, so its path alone never decides what is deleted.
     */
    private function isPrunableBackupFile(string $path): bool
    {
        if (!str_ends_with($path, '.db') && !str_ends_with($path, '.db' . GzipFile::SUFFIX)) {
            return false;
        }
        $file = realpath($path);
        $backups = realpath($this->getBackupDir());
        if ($file === false || $backups === false || PathNormalizer::onDiskKey(dirname($file)) !== PathNormalizer::onDiskKey($backups)) {
            return false;
        }
        $database = $this->mainDatabase->getDatabasePath();
        if ($database === '') {
            return true;
        }
        foreach ([$database, dirname($database) . '/' . RuntimeDatabase::DB_FILE_NAME] as $live) {
            if (PathNormalizer::onDiskKey($file) === PathNormalizer::onDiskKey(realpath($live) ?: $live)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The deployment config file this installation loads, which is what a backup snapshots
     * and what a restore recovers beside.
     *
     * {@see AppDataRoot} is the single authority, and config.json lives inside the data
     * root, at `TABULARR_DATA_DIR` or else `<app>/data`. Naming a file no install reads makes a
     * backup capture an empty snapshot, and makes a restore against a fresh root write a
     * fabricated config file into the program tree, which is neither the data root nor
     * gitignored.
     *
     * `CONFIG_INI_PATH` overrides it, which is the seam this class's tests use to keep a
     * snapshot away from a real install's config. The name is historical.
     */
    private function resolveConfigPath(): string
    {
        $override = trim((string) getenv('CONFIG_INI_PATH'));
        if ($override !== '') {
            return $override;
        }

        return AppDataRoot::configJsonPath();
    }

    /**
     * Put the archive's config file somewhere the operator can get at it, and return
     * where that was (null when there was nothing to recover, or nothing to do).
     *
     * The live config is never overwritten. A backup carries the config of the machine
     * that took it, and config.json is per-machine, because `db_dir`, `log_dir` and the
     * rest point at directories that exist on that host and nowhere else. Restoring a
     * library onto another box must not repoint it at a Windows `db_dir`, which has broken
     * this deployment before, and a restore is when the app has the least margin for a
     * config it cannot resolve. So a differing snapshot lands beside config.json under a
     * name nothing loads, and the caller reports the path.
     *
     * Writing the config path itself is left for the one case where it cannot clobber
     * anything, which is when the file is absent. In the web app it never is, because the
     * loader creates it from the template at boot and before any restore can run, but a
     * restore driven from a CLI against a root that has lost its config lands here, and
     * that is why the snapshot is taken.
     *
     * A snapshot that does not parse as JSON never becomes the config file, because the
     * loader cannot read it and the app would not boot. It lands beside it instead.
     */
    private function recoverConfigSnapshot(string $snapshot): ?string
    {
        if ($snapshot === '') {
            return null;
        }

        $configPath = $this->resolveConfigPath();

        if (!is_file($configPath)) {
            $snapshotDocument = Json::decodeValue(Json::withoutBom($snapshot), $jsonError);
            if (!is_array($snapshotDocument)) {
                $this->logger->error('The backup config snapshot is invalid: ' . ($jsonError ?? 'Expected an object.'), LogCategory::forClass(self::class));
                return $this->writeRecoveredFile($this->sidecarPath($configPath), $snapshot);
            }

            $written = $this->writeRecoveredFile($configPath, self::withoutOwnSay($snapshotDocument, $snapshot));
            if ($written !== null) {
                $this->logger->info('Recovered the config file from the backup: ' . $written, LogCategory::forClass(self::class));
            }

            return $written;
        }

        if (@file_get_contents($configPath) === $snapshot) {
            return null; // Same machine, unchanged config, so nothing to hand back.
        }

        return $this->writeRecoveredFile($this->sidecarPath($configPath), $snapshot);
    }

    /**
     * The snapshot as it becomes the config file, without {@see SettingsRegistry::HAND_EDITED_KEYS}, what
     * its connections permit, and the switch of the Tabularr Metadata Provider, so a backup never turns one
     * on. It keeps the snapshot's bytes when it holds none of them.
     *
     * @param array<mixed> $document The decoded snapshot.
     */
    private static function withoutOwnSay(array $document, string $snapshot): string
    {
        $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
        $kept = array_diff_key($global, array_flip([...SettingsRegistry::HAND_EDITED_KEYS, 'plex_provider.enabled']));
        $connections = array_map(
            static fn(mixed $row): mixed => is_array($row) ? array_diff_key($row, ['allowed_changes' => true]) : $row,
            is_array($document['connections'] ?? null) ? $document['connections'] : [],
        );
        $permits = $connections !== [] && $connections !== $document['connections'];
        if ($kept === $global && !$permits) {
            return $snapshot;
        }
        if ($kept !== $global) {
            $document['global_config'] = $kept;
        }
        if ($permits) {
            $document['connections'] = $connections;
        }

        return Json::encodeValue($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** `<config dir>/config.restored-from-backup.json`, beside the live config. */
    private function sidecarPath(string $configPath): string
    {
        return dirname($configPath) . '/config.restored-from-backup.json';
    }

    /**
     * Write a recovered config, owner-only, without creating the directory it goes in.
     *
     * There is no mkdir. The data root is created at boot by the one owner that may create
     * it, and a restore that materialises a root of its own builds the empty-install trap
     * described in {@see \App\Config\AppDataRoot} rather than recovering anything.
     *
     * A recovered config holds the same API keys and Mercure secrets as the original, so a
     * new file is reserved and chmod'd before any content goes in. That is the order
     * {@see \App\Config\Loading\ConfigDocumentLoader} uses, so the file never exists
     * world-readable with credentials in it. An existing sidecar is rewritten in place,
     * keeping whatever mode it was given.
     */
    private function writeRecoveredFile(string $path, string $content): ?string
    {
        if (!is_dir(dirname($path))) {
            $this->logger->warning(
                'Could not recover the backup config: ' . LogText::path(dirname($path)) . ' does not exist.',
                LogCategory::forClass(self::class),
            );
            return null;
        }

        if (!is_file($path)) {
            $handle = @fopen($path, 'x');
            if ($handle === false) {
                $this->logger->warning('Could not create the recovered config at ' . LogText::path($path), LogCategory::forClass(self::class));
                return null;
            }
            fclose($handle);
            @chmod($path, 0600);
        }

        if (@file_put_contents($path, $content) === false) {
            $this->logger->warning('Could not write the recovered config at ' . LogText::path($path), LogCategory::forClass(self::class));
            return null;
        }

        return $path;
    }

}
