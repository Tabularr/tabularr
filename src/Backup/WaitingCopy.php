<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteIntegrityCheck;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\GzipFile;
use App\Core\Utils\Json;

/**
 * Makes a whole backup of a database at a start, and leaves it in the working folder beside the
 * database for {@see BackupService} to move into the backup folder.
 *
 * A start has no `FileTransfer` and may meet a database at an older schema, so the copy is made
 * as {@see BackupService} makes one, in {@see BackupWorkingFolder} where SQLite can lock it, and
 * waits there whole. The next list of the backups, or the next backup, moves it into the backup
 * folder, where it is adopted and counted toward the backups kept. {@see LandingBackup} makes one
 * before a waiting restore lands, and {@see PreUpdateBackup} before an update changes the schema.
 */
final readonly class WaitingCopy
{
    public function __construct(
        private Config               $config,
        private SqliteIntegrityCheck $integrityCheck,
        private SqliteRunnerFactory  $runnerFactory,
        private LoggerInterface      $logger,
        private PrivateDataFile      $privateFiles = new PrivateDataFile(),
        private BackupRoom           $room = new BackupRoom(),
    ) {}

    /**
     * Removes the run folders that stopped backups left in the working folder beside `$dbPath`,
     * when no backup runs, and says in the log which went.
     *
     * A backup at a start runs before {@see StoppedBackups}, which needs the database at its
     * current schema, so without this a try that was killed while it copied the database left
     * its half copy on the disk through every later try. Each half copy can be as large as the
     * database, so a disk with room for one copy and not for two then refused the next backup
     * for space that the stopped one held, and an update waited on its page until a person
     * deleted a hidden folder. A caller runs this before it takes the lock for its own copy,
     * and a backup that runs in another process keeps its folder, because `$runLock` then
     * answers that one runs.
     */
    public function removeStoppedRuns(string $dbPath, BackupRunLock $runLock): void
    {
        $runLock->whenNoneRuns(function () use ($dbPath): void {
            $waiting = BackupWorkingFolder::besideDatabase($dbPath);
            foreach (BackupWorkingFolder::runs($waiting) as $run) {
                BackupWorkingFolder::removeRun($run);
                $this->logger->info('Removed the working copy of a stopped backup: ' . $run, LogCategory::forClass(self::class));
            }
        });
    }

    /**
     * Copies `$db`, whose file is `$dbPath`, under the first free name that starts with `$stem`.
     *
     * The caller holds {@see BackupRunLock}, because a settle in another process removes a run
     * folder only while no backup holds it.
     *
     * @param bool $intoTheFolder Whether a copy whose backup folder is on the same disk moves into
     *                            it at once, by a rename that cannot leave part of it there.
     * @param bool $compressLater Whether the copy stays uncompressed for its caller to compress
     *                            after the work it was made for, as {@see PreUpdateBackup} does.
     */
    public function make(SqliteConnection $db, string $dbPath, string $stem, bool $intoTheFolder = false, bool $compressLater = false): WaitingCopyOutcome
    {
        $directory = rtrim(BackupService::backupDirFor($this->config), '/\\');
        $waiting = BackupWorkingFolder::besideDatabase($dbPath);
        $name = $stem . '.db';
        for ($n = 1; self::taken($directory . '/' . $name) || self::taken($waiting . '/' . $name); $n++) {
            $name = $stem . '_' . $n . '.db';
        }
        $shortfall = $this->room->shortfall($db, $waiting);
        if ($shortfall !== null) {
            return WaitingCopyOutcome::notTaken($shortfall);
        }
        $run = BackupWorkingFolder::createRun($waiting);
        if ($run === null) {
            return WaitingCopyOutcome::notTaken('the working folder ' . $waiting . ' could not be created');
        }
        try {
            $made = $this->copyIn($db, $dbPath, $run . '/' . $name, $directory . '/' . $name, $waiting . '/' . $name, !$compressLater && $this->isOn($db, 'backups.compress'));
        } finally {
            BackupWorkingFolder::removeRun($run);
        }

        return $intoTheFolder && $made->path !== '' ? $this->intoTheFolder($made, $directory) : $made;
    }

    /**
     * Moves a waiting copy into the backup folder when both are on one disk, where a rename is
     * whole or nothing. On two disks a rename becomes a copy that a stop can leave half made under
     * a backup's name, so the copy waits for {@see BackupService}, which moves it whole.
     */
    private function intoTheFolder(WaitingCopyOutcome $made, string $directory): WaitingCopyOutcome
    {
        $waitingDisk = @stat(dirname($made->path));
        $folderDisk = is_dir($directory) ? @stat($directory) : false;
        if ($waitingDisk === false || $folderDisk === false || $waitingDisk['dev'] !== $folderDisk['dev']) {
            return $made;
        }
        $destination = $directory . '/' . basename($made->path);
        if (file_exists($destination) || !BackupArchive::finish($made->path, $destination)) {
            return $made;
        }

        return WaitingCopyOutcome::placedAt($destination);
    }

    /** Whether a backup name is taken, plain or compressed. */
    private static function taken(string $path): bool
    {
        return is_file($path) || is_file($path . GzipFile::SUFFIX);
    }

    /**
     * Makes the copy in its run folder and leaves it whole at the top of the working folder.
     *
     * @param string $path Where the copy lands in the backup folder, which its own row names.
     * @param string $waiting Where it waits beside the database until then.
     * @param bool $compress Whether the copy is compressed before it takes its waiting name.
     */
    private function copyIn(SqliteConnection $db, string $dbPath, string $working, string $path, string $waiting, bool $compress): WaitingCopyOutcome
    {
        $startedAt = hrtime(true);
        $vacuum = $db->prepare('VACUUM INTO :target');
        if ($vacuum === false) {
            $this->logger->verbose('VACUUM INTO could not be prepared: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));

            return WaitingCopyOutcome::refusedBySqlite();
        }
        $vacuum->bindValue(':target', $working, SQLITE3_TEXT);
        $this->privateFiles->createEmpty($working);
        $copied = $vacuum->execute();
        $vacuum->close();
        if ($copied === false) {
            $outcome = WaitingCopyOutcome::refusedBySqlite();
            @unlink($working);

            return $outcome;
        }
        $copiedAt = hrtime(true);
        // A check that cannot run is not a finding, as in every other backup.
        $found = $this->integrityCheck->findDamageInFile($working);
        if ($found->isSuccess() && $found->getValue() !== []) {
            @unlink($working);

            return WaitingCopyOutcome::damaged('The copy of the database failed its integrity check: ' . implode('; ', $found->getValue()));
        }
        $checkedAt = hrtime(true);
        $this->writeRow($working, $path, $dbPath);
        // The copy takes its waiting name once it is whole and compressed, so a start that dies
        // leaves no half backup where the app looks for one.
        $whole = $compress ? BackupArchive::compress($working, $this->logger) : $working;
        $this->logger->verbose(sprintf(
            'Backed up %s: copied in %.1f s, checked in %.1f s, %s.',
            LogText::name(basename($dbPath)),
            ($copiedAt - $startedAt) / 1e9,
            ($checkedAt - $copiedAt) / 1e9,
            $compress ? sprintf('compressed in %.1f s', (hrtime(true) - $checkedAt) / 1e9) : 'not compressed yet',
        ), LogCategory::forClass(self::class));
        $kept = $waiting . substr($whole, strlen($working));
        if (!BackupArchive::finish($whole, $kept)) {
            return WaitingCopyOutcome::notTaken('the copy could not be named ' . $kept);
        }
        $this->privateFiles->restrict($kept);

        return WaitingCopyOutcome::madeAt($kept, dirname($path));
    }

    /**
     * Writes the copy's own `system_backups` row, with the config.json a restore of it brings
     * back. A copy of an older schema may not take it, and then restores without its settings.
     */
    private function writeRow(string $working, string $path, string $dbPath): void
    {
        $configPath = $this->config->getConfigJsonPath();
        $config = is_file($configPath) ? (string) @file_get_contents($configPath) : '';
        try {
            $copy = new SqliteConnection($working, SQLITE3_OPEN_READWRITE);
        } catch (\Exception $e) {
            $this->logger->warning(
                'The backup of ' . LogText::name(basename($dbPath)) . ' carries no settings: ' . $e->getMessage(),
                LogCategory::forClass(self::class),
            );

            return;
        }
        try {
            $insert = $copy->prepare(
                'INSERT INTO system_backups
                    (backup_name, backup_path, backup_size_bytes, status, metadata_json,
                     config_source_path, config_json, config_settings_json, created_at)
                 VALUES
                    (:backup_name, :backup_path, 0, :status, :metadata_json,
                     :config_source_path, :config_json, :config_settings_json, :created_at)',
            );
            if ($insert === false) {
                $this->logger->warning(
                    'The backup of ' . LogText::name(basename($dbPath)) . ' carries no settings: ' . $copy->lastErrorMsg(),
                    LogCategory::forClass(self::class),
                );

                return;
            }
            $insert->bindValue(':backup_name', basename($path, '.db'), SQLITE3_TEXT);
            $insert->bindValue(':backup_path', $path, SQLITE3_TEXT);
            $insert->bindValue(':status', 'creating', SQLITE3_TEXT);
            $insert->bindValue(':metadata_json', (string) Json::encodeValue([
                'config_source_path' => $configPath,
                'app_version'        => AppVersion::full(),
                'schema_version'     => Cast::toInt($copy->querySingle('PRAGMA user_version')),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
            $insert->bindValue(':config_source_path', $configPath, SQLITE3_TEXT);
            $insert->bindValue(':config_json', $config, SQLITE3_TEXT);
            // The app_settings rows are in the copy itself.
            $insert->bindValue(':config_settings_json', '[]', SQLITE3_TEXT);
            $insert->bindValue(':created_at', DbClock::now(), SQLITE3_TEXT);
            if ($insert->execute() === false) {
                $this->logger->warning(
                    'The backup of ' . LogText::name(basename($dbPath)) . ' carries no settings: ' . $copy->lastErrorMsg(),
                    LogCategory::forClass(self::class),
                );
            }
            $insert->close();
        } finally {
            $copy->close();
        }
    }

    /** A Boolean setting as the database being copied stores it, or its default. */
    public function isOn(SqliteConnection $db, string $key): bool
    {
        $row = $this->runnerFactory->createStatementRunner($db, $this->logger)->fetchOne(
            'SELECT setting_value FROM app_settings WHERE setting_key = :key',
            [':key' => [$key, SQLITE3_TEXT]],
            'WaitingCopy setting',
            LogCategory::forClass(self::class),
        );
        $value = strtolower(trim(Cast::toString($row->isSuccess() ? ($row->getValue()['setting_value'] ?? '') : '')));

        return $value === '' ? SettingsRegistry::defaultBool($key) : in_array($value, ['1', 'true', 'yes', 'on'], true);
    }
}
