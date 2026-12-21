<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Utils\GzipFile;

/**
 * The folder beside the database where every backup is made before it moves to the backup folder.
 *
 * SQLite writes a backup only where it can lock the file, and on a CIFS share mounted with the
 * defaults `VACUUM INTO` answers "database is locked". The database's own folder is one SQLite
 * already locks. The copy is checked and compressed there, and {@see BackupService} moves it into
 * the backup folder whole through `FileTransfer`, so the backup folder never holds part of one.
 *
 * A backup in the app makes its copy in a run folder of its own, which it removes when done. A
 * stop leaves the folder, and {@see StoppedBackups} removes it once no backup holds
 * {@see BackupRunLock}, at the next start, list, or backup, and never while one runs. A backup
 * at a start removes it before its own copy, through {@see WaitingCopy::removeStoppedRuns()},
 * because that backup runs before {@see StoppedBackups} can. A start that backs up the database
 * before a waiting restore lands has no `FileTransfer`, so {@see LandingBackup} leaves its whole
 * copy at the top of this folder, and {@see BackupService} moves it on. The folder itself goes
 * when the last run folder or copy in it goes, so it is there only while a backup runs or
 * something a stopped one left waits in it.
 */
final class BackupWorkingFolder
{
    /** The folder's name beside the database. The dot hides it from a file manager. */
    public const string NAME = AppDataRoot::BACKUP_WORKING_FOLDER;

    private function __construct() {}

    /** The working folder beside the database at `$dbPath`. */
    public static function besideDatabase(string $dbPath): string
    {
        return dirname($dbPath) . '/' . self::NAME;
    }

    /**
     * Creates a run folder of its own under the working folder.
     *
     * Two backups can run at once, and the one that ends removes the working folder when it is
     * empty, which it can be for the moment between the other one creating the working folder and
     * creating its run folder in it. That run folder is then created again.
     *
     * @return string|null The run folder, or null when it could not be created.
     */
    public static function createRun(string $workingFolder): ?string
    {
        $run = $workingFolder . '/' . bin2hex(random_bytes(6));
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if (@mkdir($run, 0700, true) || is_dir($run)) {
                return $run;
            }
        }

        return null;
    }

    /** Removes a run folder and every file in it, and the working folder when nothing else is left in it. */
    public static function removeRun(string $run): void
    {
        foreach (glob($run . '/{,.}[!.]*', GLOB_BRACE | GLOB_NOSORT) ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($run);
        self::removeIfEmpty(dirname($run));
    }

    /**
     * Removes the working folder when nothing is left in it. A folder that still holds a run folder
     * or a waiting copy stays, because removing a folder that is not empty fails.
     */
    public static function removeIfEmpty(string $workingFolder): void
    {
        if (is_dir($workingFolder)) {
            @rmdir($workingFolder);
        }
    }

    /**
     * Every run folder under the working folder. {@see StoppedBackups} removes them all while
     * {@see BackupRunLock} says no backup runs.
     *
     * @return list<string>
     */
    public static function runs(string $workingFolder): array
    {
        $runs = [];
        foreach (glob($workingFolder . '/*', GLOB_NOSORT | GLOB_ONLYDIR) ?: [] as $entry) {
            if (preg_match('/^[0-9a-f]{12}$/', basename($entry)) === 1) {
                $runs[] = $entry;
            }
        }

        return $runs;
    }

    /**
     * Removes the compression files a stopped run left at the top of the folder, once untouched
     * for {@see SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS}. Run folders stay, because one
     * untouched for that long can be the source of a backup still copying to a slow share, and
     * {@see StoppedBackups} removes them once no backup runs.
     */
    public static function sweepAbandoned(string $workingFolder): void
    {
        $cutoff = time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS;
        foreach (glob($workingFolder . '/*' . BackupArchive::SCRATCH_SUFFIX, GLOB_NOSORT) ?: [] as $entry) {
            if (is_file($entry) && (int) @filemtime($entry) < $cutoff) {
                @unlink($entry);
            }
        }
    }

    /**
     * The whole copies a start left at the top of the folder for the backup folder, oldest first.
     *
     * @return list<string>
     */
    public static function waitingCopies(string $workingFolder): array
    {
        $copies = array_merge(
            glob($workingFolder . '/*.db') ?: [],
            glob($workingFolder . '/*.db' . GzipFile::SUFFIX) ?: [],
        );
        $copies = array_values(array_filter($copies, is_file(...)));
        usort($copies, static fn(string $a, string $b): int => (int) @filemtime($a) <=> (int) @filemtime($b));

        return $copies;
    }
}
