<?php

declare(strict_types=1);

namespace App\Backup\Recovery;

use App\Backup\BackupFileProbe;
use App\Backup\BackupService;
use App\Backup\BackupStaging;
use App\Backup\BackupWorkingFolder;
use App\Backup\RestoreSettlement;
use App\Config\Config;
use App\Config\ConfigSchema;
use App\Config\ConfigSchemaGate;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\DatabaseRecoveryLock;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\GzipFile;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;

/**
 * Puts back the backup an update made before it changed the database, when a newer version of
 * Tabularr wrote `tabularr.db` or `config.json` in a shape this version does not read.
 *
 * The restore offer page asks it which backup to offer and, once a person confirms, restores
 * it. Nothing here runs by itself. The offer is the newest backup whose name says an update made
 * it from a schema this version opens, which {@see PreUpdateBackupName} reads, because the
 * database whose index would list the backups is the newer one.
 *
 * A restore never deletes. The newer `tabularr.db` and `runtime.db` move aside under dated
 * `.set-aside-` names beside them, and so does the newer `config.json` when it is newer. The
 * backup takes the database's place, `runtime.db` starts empty at the next start, and the
 * settings file the backup carries takes the place of a newer one. A settings file this version
 * reads stays, because it holds the libraries and connections as they are now. The next start
 * brings the backup up to this version's schema, as it does after any restore of an older
 * backup. docs/DATABASE_RESTORE.md "Going back to an older version" has the steps.
 */
final readonly class NewerDataRestore
{
    public function __construct(
        private Config               $config,
        private BackupStaging        $staging,
        private DatabaseRecoveryLock $lock,
        private ResultHandler        $resultHandler,
        private MigrationState       $migrationState,
        private DatabaseEpoch        $databaseEpoch,
        private DatabaseFileInspector $inspector,
        private SqliteRunnerFactory  $runnerFactory,
        private LoggerInterface      $logger,
    ) {}

    /** Which of the two files a newer version wrote, as they are on disk now. */
    public function newerData(): NewerData
    {
        $database = $this->inspector->inspectWithoutTrace($this->databasePath())->schemaVersion ?? 0;
        $config = self::schemaOfConfig($this->config->getConfigJsonPath());

        return new NewerData(
            $database > SchemaMigrator::SCHEMA_VERSION ? $database : 0,
            $config > ConfigSchema::VERSION ? $config : 0,
        );
    }

    /** The newest backup an update made from a schema this version opens, or null when there is none. */
    public function offer(): ?RestoreOffer
    {
        $directory = rtrim($this->backupDirectory(), '/\\');
        $paths = array_merge(
            glob($directory . '/' . PreUpdateBackupName::PREFIX . '*.db') ?: [],
            glob($directory . '/' . PreUpdateBackupName::PREFIX . '*.db' . GzipFile::SUFFIX) ?: [],
            // A backup the update made waits beside the database until the update finishes,
            // when the backup folder is on another disk.
            BackupWorkingFolder::waitingCopies(BackupWorkingFolder::besideDatabase($this->databasePath())),
        );

        $newest = null;
        foreach ($paths as $path) {
            $name = PreUpdateBackupName::parse(basename($path));
            if ($name === null || !is_file($path)
                || $name->fromSchema > SchemaMigrator::SCHEMA_VERSION || $name->fromSchema < SchemaMigrator::MIN_SUPPORTED_VERSION) {
                continue;
            }
            if ($newest === null || $name->madeAt > $newest->name->madeAt) {
                $newest = new RestoreOffer($name, $path, (int) @filesize($path));
            }
        }

        return $newest;
    }

    /** The folder the backups are read from. */
    public function backupDirectory(): string
    {
        return BackupService::backupDirFor($this->config);
    }

    /**
     * Restores the backup named `$fileName`, which must be the one {@see offer()} names now.
     *
     * @param (\Closure(RestoreStep, string): void)|null $onStep Told each step as it begins and where the backup is copied, for the progress page.
     * @return Result<string> A success message naming where the newer files went.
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
        // The page was drawn from a look taken earlier, and another tab may have restored since.
        $newer = $this->newerData();
        if (!$newer->any()) {
            return Result::runtimeFailure('This version of Tabularr reads the database and the settings file as they are now, so nothing was changed.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $offer = $this->offer();
        if ($offer === null || $offer->name->fileName !== $fileName) {
            return Result::fileNotFoundFailure(
                'The backup ' . LogText::name($fileName) . ' is not the one this page offers now, so nothing was changed. Open the page again.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $dbPath = $this->databasePath();
        $runtimePath = dirname($dbPath) . '/' . RuntimeDatabase::DB_FILE_NAME;
        $stagingPath = SqliteFileSwap::stagingPath($dbPath);
        try {
            $staged = $this->stage($offer, $stagingPath, $newer, $onStep);
            if ($staged->isFailure()) {
                return $staged;
            }
            $configSource = $staged->getValue();

            $settled = $this->settle($dbPath, $stagingPath);
            if ($settled->isFailure()) {
                return $settled;
            }

            $onStep(RestoreStep::SetAside, $stagingPath);
            $setAside = self::setAsideNames($dbPath, $runtimePath);
            $databaseAside = $setAside[$dbPath] ?? '';
            $runtimeAside = $setAside[$runtimePath] ?? '';
            $swapped = SqliteFileSwap::swapIntoPlace($stagingPath, $dbPath, [], $setAside)->log($this->resultHandler, __METHOD__);
            if ($swapped->isFailure()) {
                return Result::fileSystemFailure('The backup could not be put in place, so the newer files were moved back. ' . ReaderMessage::of($swapped))
                    ->withCause($swapped)->withCategory(LogCategory::forClass(self::class));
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

        // Every connection this process holds reads the restored file at its next boundary.
        $this->databaseEpoch->bump()->log($this->resultHandler, __METHOD__);
        // The page that said the database is newer reads this file, so the restore writes it
        // again: the update that brings the backup up to date starts from that backup.
        $this->migrationState->startFromRestoredBackup(BackupFileProbe::schemaVersion($dbPath) ?? 0, SchemaMigrator::SCHEMA_VERSION, $offer->path)
            ->log($this->resultHandler, __METHOD__);
        DatabaseRecovery::leaveReport(
            $dbPath,
            new BackupFile($offer->name->fileName, $offer->path, $offer->bytes, $offer->name->madeAt),
            Cast::toInt($settled->getValue()),
            $this->resultHandler,
        );

        $message = 'Restored ' . $offer->name->fileName . ', the backup made before the update to ' . $offer->name->updatedBy . '. '
            . 'The newer database is kept at ' . $databaseAside . '.'
            . ($runtimeAside !== '' ? ' The newer runtime database is kept at ' . $runtimeAside . ', and the next start begins a new one.' : '');
        if ($configSource !== '') {
            $put = $this->putBackConfig($configSource);
            if ($put->isFailure()) {
                return Result::fileSystemFailure($message . ' ' . ReaderMessage::of($put))->withCause($put)->withCategory(LogCategory::forClass(self::class));
            }
            $message .= ' ' . $put->getValue();
        }

        // Warning, so the restore shows on the Events page once the database opens.
        return Result::successWithString($message, $message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Builds the backup at `$stagingPath` and judges it, and reads the settings file it carries
     * when the one in place is newer.
     *
     * @param \Closure(RestoreStep, string): void $onStep
     * @return Result<string> The settings file to put back, or '' when the one in place stays.
     */
    private function stage(RestoreOffer $offer, string $stagingPath, NewerData $newer, \Closure $onStep): Result
    {
        $onStep(RestoreStep::Copy, $stagingPath);
        $staged = $this->staging->materialiseSource($offer->path, $stagingPath)->log($this->resultHandler, __METHOD__);
        if ($staged->isFailure()) {
            return Result::fileSystemFailure(ReaderMessage::of($staged))->withCause($staged)->withCategory(LogCategory::forClass(self::class));
        }
        $onStep(RestoreStep::Check, $stagingPath);
        $refusal = $this->staging->schemaRefusal($offer->path, $stagingPath, SchemaMigrator::SCHEMA_VERSION)
            ?? $this->staging->contentRefusal($offer->path, $stagingPath);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($newer->configSchema === 0) {
            return Result::successWithString('', 'The settings file in place stays.', LogLevel::Debug);
        }

        return $this->configSnapshot($stagingPath, $offer->name->fileName);
    }

    /**
     * Ends the runs that waited in the backup, and raises its id sequences above the newer
     * database's, so no id it handed out is issued again. runtime.db starts empty, so its ids
     * set no floor.
     *
     * @return Result<int> How many runs it ended.
     */
    private function settle(string $dbPath, string $stagingPath): Result
    {
        $floors = RestoreSettlement::floorsOfFiles($dbPath, '')->log($this->resultHandler, __METHOD__);
        if ($floors->isFailure()) {
            return Result::runtimeFailure('The ID sequences of the newer database could not be read, so nothing was changed. ' . ReaderMessage::of($floors))
                ->withCause($floors)->withCategory(LogCategory::forClass(self::class));
        }
        $settled = RestoreSettlement::settle($stagingPath, $floors->getValue())->log($this->resultHandler, __METHOD__);
        if ($settled->isFailure()) {
            return Result::runtimeFailure('The tasks waiting in the backup could not be ended, so nothing was changed. ' . ReaderMessage::of($settled))
                ->withCause($settled)->withCategory(LogCategory::forClass(self::class));
        }

        return $settled;
    }

    /**
     * Where the newer `tabularr.db` and `runtime.db` go, for each of them that is there.
     *
     * The swap's journal names both, so a restore stopped at any rename, by a power cut or a
     * killed process, is finished by the next start with both kept aside, or taken back with both
     * in their places, and the next start never finds the database missing. The start after a
     * restore makes a new `runtime.db`.
     *
     * @return array<string, string>
     */
    private static function setAsideNames(string $dbPath, string $runtimePath): array
    {
        $names = [];
        foreach ([$dbPath, $runtimePath] as $path) {
            if (is_file($path)) {
                $names[$path] = SqliteFileSwap::setAsidePathFor($path);
            }
        }

        return $names;
    }

    /**
     * Moves the newer settings file aside and puts the backup's in its place.
     *
     * @return Result<string> A sentence that says where the newer file went.
     */
    private function putBackConfig(string $source): Result
    {
        $configPath = $this->config->getConfigJsonPath();
        $aside = SqliteFileSwap::setAside($configPath)->log($this->resultHandler, __METHOD__);
        if ($aside->isFailure()) {
            return Result::fileSystemFailure('The newer settings file could not be moved aside, so it is still in place, and this version of Tabularr does not start with it. '
                . ReaderMessage::of($aside))->withCause($aside)->withCategory(LogCategory::forClass(self::class));
        }
        $written = self::writeConfig($configPath, $source)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            SqliteFileSwap::putBack($aside->getValue(), $configPath)->log($this->resultHandler, __METHOD__);

            return Result::fileSystemFailure('The settings file from the backup could not be put in place, so the newer one was moved back. ' . ReaderMessage::of($written))
                ->withCause($written)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString(
            'The newer settings file is kept at ' . $aside->getValue() . ', and the one from the backup is in its place.',
            'Put back the settings file from the backup.',
            LogLevel::Debug,
        );
    }

    /**
     * The settings file a staged backup carries, when this version reads it.
     *
     * The update's backup writes its own `system_backups` row last, so the newest row holds the
     * settings file as it was before the update.
     *
     * @return Result<string>
     */
    private function configSnapshot(string $stagingPath, string $fileName): Result
    {
        try {
            $db = new SqliteConnection($stagingPath, SQLITE3_OPEN_READONLY);
        } catch (\Exception $e) {
            return Result::fileSystemFailure('The backup could not be opened to read its settings file: ' . $e->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }
        try {
            $row = $this->runnerFactory->createStatementRunner($db, $this->logger)->fetchOne(
                'SELECT config_json FROM system_backups ORDER BY id DESC',
                [],
                'NewerDataRestore settings file',
                LogCategory::forClass(self::class),
            );
        } finally {
            $db->close();
        }
        $source = $row->isSuccess() ? Cast::toString($row->getValue()['config_json'] ?? '') : '';
        $document = Json::decodeValue(Json::withoutBom($source), $jsonError);
        if (!is_array($document) || !is_array($document['global_config'] ?? null) || ConfigSchemaGate::refusalForDocument($document) !== null) {
            return Result::invalidArgumentFailure(
                'The settings file was written by a newer version, and the backup ' . LogText::name($fileName) . ' carries no settings file this version reads, so nothing was changed.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($source, 'Read the settings file the backup carries.', LogLevel::Debug);
    }

    /**
     * Writes `$source` as config.json exactly as it is, beside it first and then renamed over it,
     * so a reader sees one file or the other. It skips {@see \App\Config\Writing\ConfigJsonStore},
     * because that store stamps this version's schema on what it writes, and an older settings
     * file keeps its own, so the next start converts it.
     *
     * @return Result<null>
     */
    private static function writeConfig(string $configPath, string $source): Result
    {
        $temporaryPath = $configPath . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temporaryPath, $source, LOCK_EX) !== strlen($source)) {
            @unlink($temporaryPath);

            return Result::fileSystemFailure('Could not write ' . LogText::path($temporaryPath) . ', the settings file from the backup.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        (new PrivateDataFile())->restrict($temporaryPath);
        if (!@rename($temporaryPath, $configPath)) {
            @unlink($temporaryPath);

            return Result::fileSystemFailure('Could not put the settings file from the backup in place as ' . LogText::path($configPath) . '.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Put back the settings file from the backup at ' . LogText::path($configPath) . '.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    private function databasePath(): string
    {
        return MainDatabase::pathFor($this->config);
    }

    /** The schema a settings file is at, or 0 when it is missing or cannot be read. */
    private static function schemaOfConfig(string $path): int
    {
        $source = @file_get_contents($path);
        $document = is_string($source) ? Json::decodeValue(Json::withoutBom($source), $jsonError) : null;
        $version = is_array($document) ? ($document['schema_version'] ?? null) : null;

        return is_int($version) ? $version : (is_string($version) && ctype_digit($version) ? (int) $version : 0);
    }
}
