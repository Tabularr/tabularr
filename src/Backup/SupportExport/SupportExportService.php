<?php

declare(strict_types=1);

namespace App\Backup\SupportExport;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\AddressStandIns;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\GzipFile;
use App\Core\Utils\ListWords;

/**
 * Produces a copy of the library database that is safe to send to someone else.
 *
 * A backup carries every credential, because restoring one has to bring the installation
 * back whole. See {@see \App\Backup\ConfigRestoreSection}. That makes the artifact a user reaches for
 * when asked to send their database the one artifact they must never send. Without this,
 * the answer to a support request is to send logs and hope, because there is no way to hand
 * over the real data without handing over the keys to every service on their network.
 *
 * So this takes the same `VACUUM INTO` copy a backup takes, has
 * {@see SupportExportSanitizer} remove the credentials and compact the file, and gzips it.
 * The result holds the full library, every `media_files` row, the identity chain, the job
 * history and the settings, and no secrets.
 *
 * It produces two files, because the task logs live in a second database. `VACUUM INTO`
 * copies one schema, and `jobs` is half the story. The per-run detail a support request is
 * usually about, `job_logs`, `job_listed_files`, `job_files` and `job_data_groups`, lives in runtime.db,
 * attached as schema `runtime`. See {@see \App\Core\Database\RuntimeDatabase}. Exporting
 * only `main` ships `jobs` rows whose log output the recipient cannot see, which is the
 * thing they asked for. The second file is cheap, because runtime.db is megabytes beside a
 * library measured in gigabytes.
 *
 * The task half is best effort. It is copied off the same connection, so a connection that
 * never attached the schema, or a copy that fails, costs a warning and the library export
 * still lands. The alternative is refusing to produce the big file because the small one
 * was unavailable.
 *
 * This is not a backup and must not be mistaken for one. The export lands in
 * {@see AppDataRoot::supportExportDir()} and never in the backup directory, because
 * `BackupService` adopts loose database files it finds there and restoring an adopted
 * support export blanks the user's connections, tokens and login. The two directories are
 * separate so that mistake is not available to make.
 *
 * It is big, and that is not fixable here. The export is the whole database, so on a large
 * library it is gigabytes even compressed. There is no useful subset to ship instead,
 * because the tables that dominate the file, `media_files`, `mediaserver_*` and
 * `mediainfo_*`, are the ones a library bug lives in. The size is reported back to the
 * caller so the user learns it from the task line rather than from a failed upload.
 */
class SupportExportService
{
    /**
     * Suffix every transient working file carries, so a run killed mid-copy leaves
     * something the next run collects rather than something that looks finished.
     *
     * The distinction matters more here than for a backup: a truncated file named like a
     * completed export is a file a user would upload, and the missing half is the half
     * that had the redactions applied to it.
     */
    private const string SCRATCH_SUFFIX = '.tmp';

    /** Filename stem, also the glob root for pruning superseded exports. */
    public const string NAME_PREFIX = 'support-export_';

    /**
     * What the runtime-database half of the export is called, appended to the shared stem so
     * both files sort together and the prune globs below match them with one pattern.
     */
    public const string RUNTIME_SUFFIX = '_runtime';

    /**
     * Free space to insist on before starting, as a multiple of the library database.
     *
     * Peak usage in the export directory is the working copy (about the size of the
     * database) plus the gzip of it (roughly a sixth) before the copy is removed. The
     * estimate is conservative, and `VACUUM INTO` usually produces something smaller than
     * the source, because the failure it replaces is a raw SQLite error from the middle of
     * a multi-minute copy.
     */
    private const float PEAK_DISK_RATIO = 1.2;

    public function __construct(
        private readonly MainDatabase        $mainDatabase,
        private readonly SupportExportSanitizer $sanitizer,
        private readonly ByteFormatter          $byteFormatter,
        private readonly LoggerInterface        $logger,
        private readonly PrivateDataFile        $privateFiles = new PrivateDataFile(),
    ) {}

    public function getExportDir(): string
    {
        return AppDataRoot::supportExportDir();
    }

    /**
     * Write a sanitized, compressed copy of the database and return where it landed.
     *
     * `tasks_path` is `''` when the task-log database could not be included; that is a
     * warning in the log and a smaller export, never a failed one.
     *
     * @return Result<array{path: string, size_bytes: int, compressed: bool, redacted_tables: int, purged_tables: int, tasks_path: string, tasks_size_bytes: int}>
     */
    public function createExport(): Result
    {
        $dir = $this->getExportDir();
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            return Result::fileSystemFailure('Failed to create the support export folder: ' . LogText::path($dir))->withCategory(LogCategory::forClass(self::class));
        }

        // Collect working files an earlier run was killed before it could remove. Nothing
        // else ever sweeps this directory, and an abandoned scratch file is a full-size
        // copy of the database. Before the space check, so the space it frees counts.
        $this->sweepAbandonedScratch($dir);

        $spaceResult = $this->checkFreeSpace($dir);
        if ($spaceResult->isFailure()) {
            return $spaceResult;
        }

        $name = self::NAME_PREFIX . AppVersion::display() . '_' . gmdate('Ymd_His');
        $working = $dir . '/' . $name . '.db.' . bin2hex(random_bytes(4)) . self::SCRATCH_SUFFIX;

        $db = $this->mainDatabase->getDb();
        // VACUUM INTO takes an expression for the file name, so the path is bound.
        if (!$this->vacuumInto($db, '', $working)) {
            @unlink($working);
            return Result::databaseFailure('Failed to copy the database: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        // Redact before anything leaves this method. Every failure path from here on
        // removes the working file rather than leaving a copy of the live database, keys
        // included, in a directory whose promise is the opposite.
        // One object of each for both files, so an address has one stand-in in the whole export, and
        // the stored secrets the library copy holds are replaced in the task-log copy too.
        $standIns = new AddressStandIns();
        $storedSecrets = new StoredSecrets();
        if (!$storedSecrets->readFiles(AppDataRoot::configJsonPath(), AppDataRoot::plexProviderKeyPath(), AppDataRoot::claimCodePath())) {
            $this->logger->warning(
                'Could not read every secret the data root keeps in a file, so the support export may hold one that text repeats.',
                LogCategory::forClass(self::class),
            );
        }
        // The login tokens metadata providers issued live in runtime.db, and a library row can repeat one too.
        if (self::hasRuntimeSchema($db) && !$storedSecrets->readFrom($db, $this->logger, 'runtime')) {
            $this->logger->warning(
                'Could not read the login tokens of the metadata providers, so the support export may hold one that text repeats.',
                LogCategory::forClass(self::class),
            );
        }
        $sanitizeResult = $this->sanitizer->apply($working, standIns: $standIns, storedSecrets: $storedSecrets);
        if ($sanitizeResult->isFailure()) {
            @unlink($working);
            return $sanitizeResult;
        }
        $counts = $sanitizeResult->getValue();

        $finalPath = $this->compress($working, $dir . '/' . $name . '.db');
        if ($finalPath === '') {
            @unlink($working);
            return Result::fileSystemFailure('Failed to finish writing the support export.')->withCategory(LogCategory::forClass(self::class));
        }

        $size = is_file($finalPath) ? (int) @filesize($finalPath) : 0;
        $this->logger->info('Support export created: ' . LogText::path($finalPath) . ' (' . $size . ' bytes)', LogCategory::forClass(self::class));

        // The library file is on disk and safe to hand over from here on, so the task-log
        // half can only add to the export or leave it as it is.
        $tasksPath = $this->exportRuntimeDatabase($dir, $name, $standIns, $storedSecrets);
        $tasksSize = $tasksPath !== '' && is_file($tasksPath) ? (int) @filesize($tasksPath) : 0;

        // Prune only after this one is safely on disk, so a failed run never costs the
        // user the export they already had.
        $this->pruneSupersededExports($dir, [$finalPath, $tasksPath]);

        return Result::successWithArray([
            'path'             => $finalPath,
            'size_bytes'       => $size,
            'compressed'       => str_ends_with($finalPath, GzipFile::SUFFIX),
            'redacted_tables'  => $counts['redacted_tables'],
            'purged_tables'    => $counts['purged_tables'],
            'tasks_path'       => $tasksPath,
            'tasks_size_bytes' => $tasksSize,
        ], 'Support export created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Copy, redact and compress the attached task-log database, returning where it landed
     * or `''` when it could not be included.
     *
     * Every path is best effort, because of the size asymmetry. This file is megabytes
     * where the library is gigabytes, so failing the whole run over it throws away minutes
     * of work and the artifact the user asked for. Each way out logs a warning naming the
     * step, because a one-file export otherwise looks like a normal one.
     *
     * The redaction pass runs even though none of {@see SupportExportSanitizer}'s tables
     * live here. Every one is skipped as absent, which is the path an older schema takes.
     * It costs nothing and means a credential-shaped column added to runtime.db later
     * is covered by the list rather than by whoever remembers this decision. The same
     * pass also redacts credentials in every text value, because task logs keep the raw
     * output of tools and HTTP calls. A copy whose text cannot be redacted is left out.
     *
     * The stored secrets are read again from the live library database once this copy is taken,
     * because a key saved after the library copy can already stand in the task logs. The values the
     * library copy held are replaced either way, so a read that fails costs a warning only.
     */
    private function exportRuntimeDatabase(string $dir, string $name, AddressStandIns $standIns, StoredSecrets $storedSecrets): string
    {
        $db = $this->mainDatabase->getDb();

        // A connection that never attached the schema is not an error: bin/ entry points
        // that do not touch runtime.db legitimately run without it.
        if (!self::hasRuntimeSchema($db)) {
            $this->logger->warning(
                'The runtime database is not attached to this connection, '
                . 'so the support export will not include task logs.',
                LogCategory::forClass(self::class),
            );

            return '';
        }

        $target = $dir . '/' . $name . self::RUNTIME_SUFFIX . '.db';
        $working = $target . '.' . bin2hex(random_bytes(4)) . self::SCRATCH_SUFFIX;

        // The schema name is required: a bare VACUUM INTO would copy `main` a second time.
        if (!$this->vacuumInto($db, 'runtime', $working)) {
            @unlink($working);
            $this->logger->warning(
                'Could not copy the runtime database, so the support export '
                . 'will not include task logs: ' . $db->lastErrorMsg(),
                LogCategory::forClass(self::class),
            );

            return '';
        }

        if (!$storedSecrets->readFrom($db, $this->logger)) {
            $this->logger->warning(
                'Could not read the stored secrets again for the task logs of the support export, '
                . 'so only the ones the library copy held are replaced: ' . $db->lastErrorMsg(),
                LogCategory::forClass(self::class),
            );
        }

        $sanitizeResult = $this->sanitizer->apply($working, redactFreeText: true, standIns: $standIns, storedSecrets: $storedSecrets);
        if ($sanitizeResult->isFailure()) {
            @unlink($working);
            $this->logger->warning(
                'Could not redact the runtime database copy, so it was dropped '
                . 'from the support export: ' . $sanitizeResult->getMessage(),
                LogCategory::forClass(self::class),
            );

            return '';
        }

        $finalPath = $this->compress($working, $target);
        if ($finalPath === '') {
            @unlink($working);
            $this->logger->warning('Could not place the runtime database export.', LogCategory::forClass(self::class));

            return '';
        }

        $this->logger->info('Task log export created: ' . LogText::path($finalPath), LogCategory::forClass(self::class));

        return $finalPath;
    }

    /**
     * Refuse before the copy starts when the volume cannot hold it.
     *
     * Without this the failure is a raw SQLite error from the middle of a multi-minute
     * `VACUUM INTO`, which reads as a corrupt database rather than a full disk. Both
     * unknowns are treated as "go ahead": a database whose size cannot be read and a
     * volume whose free space cannot be queried are not evidence of a problem, and a
     * preflight that blocks on its own ignorance is worse than the error it prevents.
     *
     * @return Result<null>
     */
    private function checkFreeSpace(string $dir): Result
    {
        $dbPath = $this->mainDatabase->getDatabasePath();
        $dbSize = is_file($dbPath) ? (int) @filesize($dbPath) : 0;
        $free = @disk_free_space($dir);

        if ($dbSize <= 0 || $free === false) {
            return Result::success('Free space could not be checked; continuing.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $needed = (int) ($dbSize * self::PEAK_DISK_RATIO);
        if ((int) $free >= $needed) {
            return Result::success('Free space checked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::fileSystemFailure(sprintf(
            'Not enough free space for a support export in %s: about %s is needed and %s is free.',
            LogText::path($dir),
            $this->byteFormatter->format($needed),
            $this->byteFormatter->format((int) $free),
        ))->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gzip the sanitized working file into place, returning the path the export now lives
     * at, or `''` when even the uncompressed fallback could not be placed.
     *
     * The redaction is the success condition rather than the compression. A box without
     * ext-zlib or with a full disk gets a larger file rather than a refusal, so a failed
     * deflate falls back to renaming the sanitized working file to `<name>.db`.
     *
     * Unlike a backup this never consults `backups.compress`. An export exists to be moved
     * across a network, and that setting is about how much disk the user wants their local
     * recovery points to occupy.
     */
    private function compress(string $working, string $uncompressedTarget): string
    {
        $target = $uncompressedTarget . GzipFile::SUFFIX;
        // The deflate target must end in SCRATCH_SUFFIX too, not merely start from a name
        // that does. Spelled `$working . '.gz'` it would be `<…>.tmp.gz`, which the sweep's
        // `*.tmp` glob does not match. Compression is the slowest step here, so a run
        // killed during it is the run most likely to strand something, and that something
        // is a multi-gigabyte file in a directory nothing else cleans.
        $deflating = $uncompressedTarget . GzipFile::SUFFIX . '.' . bin2hex(random_bytes(4)) . self::SCRATCH_SUFFIX;

        if (GzipFile::compress($working, $deflating, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL)
            && @rename($deflating, $target)) {
            @unlink($working);
            return $target;
        }

        @unlink($deflating);
        $this->logger->warning('Could not compress the support export; leaving it uncompressed.', LogCategory::forClass(self::class));

        return @rename($working, $uncompressedTarget) ? $uncompressedTarget : '';
    }

    /**
     * Remove working files a killed run left behind.
     *
     * The glob is `*.tmp*`, not `*.tmp`, so it also collects the sidecars SQLite writes
     * beside the copy while it is being redacted (`<…>.tmp-journal`, and `-wal`/`-shm` if
     * a future change ever puts the copy in WAL mode). A journal for a multi-row UPDATE
     * over a library-sized table is not a small file, and nothing else ever looks in this
     * directory. The trailing wildcard is safe here because every file in it is written
     * by this class.
     */
    private function sweepAbandonedScratch(string $dir): void
    {
        foreach (glob($dir . '/*' . self::SCRATCH_SUFFIX . '*') ?: [] as $path) {
            if (is_file($path) && @unlink($path)) {
                $this->logger->debug('Removed an abandoned working file: ' . LogText::path($path), LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Keep only the export just written.
     *
     * An export is a snapshot taken to answer one question, and it is the size of the
     * whole database. A directory accumulating them is a disk-space bug on the large
     * libraries that produce the biggest files. The ones
     * being kept are the pair the user just asked for, and the task's outcome line says
     * that older ones were removed.
     *
     * `$keepPaths` carries both halves for a reason: keeping only the library file would
     * make every run delete the task-log export it had just written.
     *
     * @param list<string> $keepPaths Paths to spare; `''` entries are ignored.
     */
    private function pruneSupersededExports(string $dir, array $keepPaths): void
    {
        $keep = array_values(array_filter($keepPaths, static fn(string $path): bool => $path !== ''));

        // Both halves end in `.db` or `.db.gz`, so the same two patterns cover the pair.
        $patterns = [
            $dir . '/' . self::NAME_PREFIX . '*.db',
            $dir . '/' . self::NAME_PREFIX . '*.db' . GzipFile::SUFFIX,
        ];

        $removed = 0;
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $path) {
                if (in_array($path, $keep, true) || !is_file($path)) {
                    continue;
                }
                if (@unlink($path)) {
                    $removed++;
                    $this->logger->debug('Removed a superseded support export: ' . LogText::path($path), LogCategory::forClass(self::class));
                }
            }
        }

        if ($removed > 0) {
            $this->logger->info('Removed ' . CountFormatter::withNoun($removed, 'superseded support export', 'superseded support exports') . '.', LogCategory::forClass(self::class));
        }
    }

    /**
     * What the export leaves out, for the settings page and the task outcome, which make the
     * same promise. {@see SupportExportSanitizer::REMOVED_NAMES} names every table it clears or masks.
     */
    public static function redactionSummary(): string
    {
        return ListWords::joined(array_values(SupportExportSanitizer::REMOVED_NAMES));
    }

    /**
     * Copies one schema of an open database into a new file with `VACUUM INTO`, with
     * `secure_delete` on for the copy, so its pages hold no bytes beyond their rows.
     *
     * The copy builds each page in a buffer that held earlier rows while the tree grew, and
     * without `secure_delete` the unused space of a finished page keeps them. The sanitizer
     * then clears the rows and leaves those bytes, keys included. The copy takes the setting
     * of `main` whichever schema it copies, so `main` is switched on for the copy and set
     * back after it.
     *
     * The file name is an expression in SQLite's grammar, so it is bound rather than escaped
     * into a literal. A schema name is an identifier and cannot be bound, so it is quoted,
     * and an empty one means `main`, which is the form that takes no name at all.
     */
    /** Whether runtime.db is attached to the connection as the schema `runtime`. */
    private static function hasRuntimeSchema(SqliteConnection $db): bool
    {
        return $db->querySingle("SELECT 1 FROM pragma_database_list WHERE name = 'runtime'") !== null;
    }

    private function vacuumInto(SqliteConnection $db, string $schema, string $target): bool
    {
        $previous = $db->querySingle('PRAGMA main.secure_delete');
        if (!$db->exec('PRAGMA main.secure_delete=ON')) {
            $this->logger->warning(
                'Could not prepare the database copy: ' . $db->lastErrorMsg(),
                LogCategory::forClass(self::class),
            );

            return false;
        }

        // The copy holds every key until the sanitizer clears it, so it is the account's alone.
        $this->privateFiles->createEmpty($target);
        /* sql-identifier: the schema is quoted through SqlIdentifier and the target is bound */
        $statement = $db->prepare(
            'VACUUM ' . ($schema === '' ? '' : SqlIdentifier::quote($schema) . ' ') . 'INTO :target',
        );
        $copied = false;
        if ($statement === false) {
            $this->logger->warning(
                'Could not prepare the database copy: ' . $db->lastErrorMsg(),
                LogCategory::forClass(self::class),
            );
        } else {
            $statement->bindValue(':target', $target, SQLITE3_TEXT);
            $copied = $statement->execute() !== false;
            $statement->close();
        }

        // The live connection serves every later request, so it keeps the setting it had.
        $db->exec('PRAGMA main.secure_delete=' . (in_array($previous, [1, 2], true) ? (string) $previous : '0'));

        return $copied;
    }
}
