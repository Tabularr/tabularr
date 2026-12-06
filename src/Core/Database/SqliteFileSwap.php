<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Json;

/**
 * Puts a different SQLite file in place of a live one, without destroying either.
 *
 * Copying over the live path discards the new file. The app runs its databases in WAL mode,
 * so `tabularr.db` is two thirds of the database and `tabularr.db-wal` and `-shm`
 * are the rest, with the `-wal` carrying committed pages that are not in the main file yet.
 * A WAL's commit frame records how many pages the database has after that commit, and a
 * checkpoint applies that size to the main file, so a stale WAL truncates the main file back
 * to the size the old database was.
 *
 * `copy($source, $dbPath)` writes into the inode every open connection holds and leaves the
 * old sidecars beside it. The next connection to touch the database finds a `-wal` it
 * believes belongs to the file it opened, checkpoints it, and the restore is gone. On
 * 2026-08-12 a restore copied a 5.87 GB backup over the live database, reported success, and
 * left a 1 MB file, the size of the empty database that had been there a second earlier. It
 * reproduced with 9.1 MB copied in and 8 KB left after one unrelated reader opened the
 * database.
 *
 * The swap therefore runs in three steps:
 *
 *  1. move the sidecars to a recovery name, so nothing can replay the outgoing database's
 *     WAL into the incoming one, and give the outgoing main file a second name with a hard
 *     link. The `-wal` holds committed rows, so it is moved, and deleted only once the swap
 *     has succeeded;
 *  2. rename rather than copy. A rename swaps the directory entry and leaves the old inode
 *     to whoever holds it open, so a connection that predates the swap keeps reading the
 *     database it opened and can never write a page into the file that replaced it. A
 *     `copy()` gives every one of those connections a hand on the new file;
 *  3. delete the sidecars again, then the recovery names.
 *
 * A refusal at any step puts the outgoing files back, and the incoming file stays where the
 * caller staged it. A rollback that is itself refused deletes nothing and names every file it
 * left, because each of them may be the only copy of something.
 *
 * Every swap syncs the incoming file and writes {@see JOURNAL_SUFFIX} before its first rename, so
 * the next start finishes or takes back one that a power cut ended. One with nothing to put back
 * is finished even before its landing rename, so the database name is never left empty. A swap inside the running app holds
 * {@see APPLY_LOCK_SUFFIX} shared meanwhile, which keeps a start from settling it.
 *
 * The hard link keeps `$dbPath` occupied for the whole swap, so a process opening the
 * database meanwhile finds the outgoing one rather than a free name to create an empty
 * database at. A filesystem without hard links moves the outgoing main file aside instead,
 * which frees the name between the two renames. On Windows a connection holds its `-wal`
 * and `-shm` open without delete sharing, so while any connection is open step 1 is refused
 * at the first sidecar, before the link exists.
 *
 * The staging file is on the same filesystem as the database, which is what
 * {@see stagingPath()} is for, and why a restore stages beside the database rather than in
 * the backup directory, which may be a different mount.
 *
 * One window stays open. A connection mid-write during step 1 can create a fresh `-wal`
 * before step 2 lands, describing the outgoing database, and step 3 sweeps it. The reverse
 * window, where a connection opens the new file between steps 2 and 3 and has its own
 * legitimate WAL deleted, costs the pages it had not checkpointed, against a total loss if
 * the stale one survives. Both windows are microseconds wide, and the caller asks the
 * supervisor to restart the app immediately afterwards.
 */
final class SqliteFileSwap
{
    /** The suffix every staging copy carries, so an abandoned one is recognizably disposable. */
    public const string STAGING_SUFFIX = '.tmp';

    /** The infix identifying a staging file as a restore's, for the abandoned-file sweep. */
    public const string STAGING_INFIX = '.restore-';

    /**
     * The suffix of a database waiting to be swapped in at the next boot.
     *
     * It is the Windows path. POSIX renames over an open file, so a restore lands there
     * while the app runs and nothing is deferred. On a Windows 10 host under PHP 8.5, with
     * any SQLite connection open on the target, `rename()` over it, `rename()` of it aside
     * and `unlink()` of it all fail, and that includes connections held by the scheduler and
     * the task worker, which are separate processes the web tier cannot close a handle for.
     * The incoming database is parked under this name and {@see applyPending()} swaps it in
     * at the next boot, before anything has opened anything.
     */
    public const string PENDING_SUFFIX = '.pending-restore';

    /**
     * The suffix of the config snapshot traveling with a pending database.
     *
     * A restore restores the installation, and half of it, the libraries and connections,
     * lives in config.json rather than in the database. On the deferred path the two move
     * together or not at all, because a config.json naming libraries the live database has
     * never heard of is the mismatch a database-only restore produces in mirror image. The
     * snapshot is parked beside the pending database and becomes applicable once
     * {@see applyPending()} has swapped that database in.
     */
    public const string PENDING_CONFIG_SUFFIX = '.pending-restore-config';

    /**
     * The suffix of a config snapshot whose database has landed and which is waiting for a
     * process that can apply it.
     *
     * It is a separate name from {@see PENDING_CONFIG_SUFFIX}, and the rename between them
     * carries the fact that the restored database is live. The applier cannot establish that
     * for itself, because it runs at boot, long after the swap.
     */
    public const string APPLICABLE_CONFIG_SUFFIX = '.restored-config';

    /**
     * The suffix of what each connection served before a pending restore, and of the same
     * file once that database has landed.
     *
     * The restored tables already agree with the restored settings, so the boot that applies
     * them cannot read what the connections served before. The restore reads it before the
     * database is parked and leaves it here, and the boot hands it to the settings it applies.
     */
    public const string PENDING_SERVING_SUFFIX = '.pending-restore-serving';

    /** @see PENDING_SERVING_SUFFIX */
    public const string APPLICABLE_SERVING_SUFFIX = '.restored-serving';

    /**
     * The suffix of the post-restore report traveling with a pending database, and of the
     * same report once that database has landed.
     *
     * It is the two-name handshake the config snapshot above uses, for the same reason and
     * with one difference in what it protects. A config applied too early misconfigures the
     * app, and a report shown too early tells the user their restore is done while the swap
     * is still waiting for a boot that may be refused again.
     */
    public const string PENDING_REPORT_SUFFIX = '.pending-restore-report';

    /** @see PENDING_REPORT_SUFFIX */
    public const string APPLICABLE_REPORT_SUFFIX = '.restored-report';

    /**
     * The suffix of the lock file {@see applyPending()} holds while it swaps a parked database in.
     *
     * Every process and every FrankenPHP worker thread runs that swap at boot, and they boot
     * together. A swap that runs while another of them opens the database moves the outgoing
     * `-wal` aside, is refused at the main file, and cannot put the `-wal` back once the opener
     * has made a new one, so the live database opens without its committed pages. On Windows a
     * rename also follows the open file rather than its name, so two swaps of one parked file
     * can both succeed.
     *
     * The swap holds it exclusively. A caller that goes on to open the outgoing database holds
     * it shared until its process ends, so no other process or thread starts a swap meanwhile.
     * A restore that parks, one that lands while the app runs, and a Cancel hold it shared too.
     */
    public const string APPLY_LOCK_SUFFIX = '.swap.lock';

    /**
     * The suffix of the record a swap leaves while it runs.
     *
     * It names the recovery files, the incoming file, the settings that belong with it, and the
     * size and time of both databases, so the next boot finishes or takes back a swap its process
     * died in. Without it a stop between the renames leaves the live database without its
     * committed pages, and a stop after them leaves the restored database without its settings.
     * A swap that cannot write it does not begin.
     */
    public const string JOURNAL_SUFFIX = '.swap-journal';

    /**
     * The suffix of each file of an older parked restore while {@see park()} replaces it.
     *
     * A companion the older restore did not have gets an empty one. The companions move first and
     * the database last, so the older restore is put back whole from any point.
     */
    public const string OLDER_SUFFIX = '.older';

    /** The suffix of the lock a boot holds while it applies what a landed restore brought. */
    public const string LANDED_LOCK_SUFFIX = '.restored.lock';

    /**
     * The suffix of the lock every restore holds shared from {@see stagingPath()} until
     * {@see releaseStaging()}, so a start deletes a staging copy only when it can hold the lock
     * exclusively, which is when no restore is running. The system releases it when the restore's
     * process dies, so the copy a killed restore left is deleted by the next start.
     */
    public const string STAGING_LOCK_SUFFIX = '.staging.lock';

    /** The infix of a database {@see setAside()} moved out of the way, before its date. */
    public const string SET_ASIDE_INFIX = '.set-aside-';

    /** How often a caller looks again for a swap to settle that nobody could, about 5 seconds in all. */
    private const int SETTLE_ROUNDS = 500;

    /** The parked companions, each as its pending suffix and the suffix it lands under. */
    private const array COMPANIONS = [
        self::PENDING_CONFIG_SUFFIX  => self::APPLICABLE_CONFIG_SUFFIX,
        self::PENDING_SERVING_SUFFIX => self::APPLICABLE_SERVING_SUFFIX,
        self::PENDING_REPORT_SUFFIX  => self::APPLICABLE_REPORT_SUFFIX,
    ];

    /**
     * The shared locks this thread holds, by database path, once it has left a parked database
     * for the next start. They end with the process, which is when the database is closed.
     *
     * @var array<string, resource>
     */
    private static array $leftForNextStart = [];

    /**
     * The shared locks of the swaps {@see finishInPlace()} has not ended yet, by database path.
     * Null where the lock file cannot be opened.
     *
     * @var array<string, resource|null>
     */
    private static array $inPlace = [];

    /**
     * The shared lock each staging copy of this process holds, by the copy's path, until
     * {@see releaseStaging()}. Null where the lock file cannot be opened.
     *
     * @var array<string, resource|null>
     */
    private static array $stagingHolds = [];

    private function __construct() {}

    /**
     * A disposable path to build the incoming database at, beside `$dbPath`.
     *
     * It is the same directory because {@see swapIntoPlace()} finishes with a `rename()`,
     * and a rename is atomic, and on most platforms a rename at all, only within one
     * filesystem. The random tail keeps two concurrent restores apart and marks the file as
     * nobody's data.
     *
     * It takes the shared lock of {@see STAGING_LOCK_SUFFIX} before the copy exists, so a start
     * never deletes the copy of a running restore, and the caller gives it back with
     * {@see releaseStaging()} once the copy is gone or in place. A lock file that cannot be opened
     * holds nothing, so a start that cannot open it either deletes nothing.
     */
    public static function stagingPath(string $dbPath): string
    {
        $stagingPath = $dbPath . self::STAGING_INFIX . bin2hex(random_bytes(6)) . self::STAGING_SUFFIX;
        $lock = @fopen(self::stagingLockPath($dbPath), 'ce');
        if ($lock !== false && !flock($lock, LOCK_SH)) {
            fclose($lock);
            $lock = false;
        }
        self::$stagingHolds[$stagingPath] = $lock === false ? null : $lock;

        return $stagingPath;
    }

    /** Gives back the lock {@see stagingPath()} took for `$stagingPath`, after the copy is gone or in place. */
    public static function releaseStaging(string $stagingPath): void
    {
        $lock = self::$stagingHolds[$stagingPath] ?? null;
        unset(self::$stagingHolds[$stagingPath]);
        if ($lock !== null) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** The lock every restore holds shared while its staging copy exists. */
    public static function stagingLockPath(string $dbPath): string
    {
        return $dbPath . self::STAGING_LOCK_SUFFIX;
    }

    /**
     * Deletes every staging copy beside `$dbPath`, with its sidecars, when no restore holds the
     * lock of {@see STAGING_LOCK_SUFFIX}, which is when a restore that was killed left them.
     *
     * A start, a backup, and a restore before it stages its own copy all sweep through here, so a
     * copy is judged by the lock its restore holds and never by its age, because a restore can
     * outlast any age, as one that waits on its safety backup of a large database does. A sweep
     * with no staging copy reads the folder once and takes no lock. One that finds a copy while a
     * restore runs deletes nothing, and a later sweep deletes what is left.
     */
    public static function deleteAbandonedStaging(string $dbPath): void
    {
        $copies = glob(self::stagingGlob($dbPath)) ?: [];
        if ($copies === []) {
            return;
        }
        $lock = @fopen(self::stagingLockPath($dbPath), 'ce');
        if ($lock === false) {
            return;
        }
        if (flock($lock, LOCK_EX | LOCK_NB)) {
            foreach ($copies as $copy) {
                foreach (['', '-wal', '-shm', '-journal'] as $sidecar) {
                    if (is_file($copy . $sidecar)) {
                        @unlink($copy . $sidecar);
                    }
                }
            }
            flock($lock, LOCK_UN);
        }
        fclose($lock);
    }

    /** Glob matching every staging file for `$dbPath`, for sweeping abandoned ones. */
    public static function stagingGlob(string $dbPath): string
    {
        return $dbPath . self::STAGING_INFIX . '*' . self::STAGING_SUFFIX;
    }

    /**
     * Moves `$stagingPath` into place as `$dbPath`, taking the outgoing database's WAL and
     * shared-memory sidecars with it.
     *
     * The caller runs one such swap at a time. With `$landing`, the journal stays until
     * {@see finishInPlace()}, so a start after a process that died before it applied them finds
     * each of them under its landed name.
     *
     * With `$setAside`, the outgoing database is kept rather than deleted, and other databases in
     * its folder, such as `runtime.db`, move aside with the swap. The journal names each of them,
     * so a start after a process that died at any rename either finishes the swap and leaves them
     * aside, or takes it back and puts every one of them back where it was. The caller takes each
     * name from {@see setAsidePathFor()}.
     *
     * @param array<string, string> $landing What belongs with the incoming database, keyed by
     *                                       {@see APPLICABLE_CONFIG_SUFFIX} and its siblings.
     * @param array<string, string> $setAside Where each database that is kept goes, by its path:
     *                                        `$dbPath` for the outgoing database, and any other
     *                                        file in the same folder, which moves with its sidecars
     *                                        before the swap begins.
     * @return Result<null> A failure leaves `$stagingPath` where it was, so the caller's
     *                      cleanup still owns it, and puts the outgoing files back. On
     *                      Windows a rename over a file another process holds open fails,
     *                      which is the normal case there and logs at verbose. A rollback that
     *                      is itself refused names the files it kept for recovery.
     */
    public static function swapIntoPlace(string $stagingPath, string $dbPath, array $landing = [], array $setAside = []): Result
    {
        if (!is_file($stagingPath)) {
            return Result::fileNotFoundFailure(
                'Nothing staged to swap in at ' . LogText::path($stagingPath) . '.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        // It waits here for a start that is landing a parked restore.
        $lock = self::holdShared($dbPath);
        $journal = self::journalPath($dbPath);
        clearstatcache(true, $journal);
        if (is_file($journal)) {
            self::release($lock);

            return Result::fileSystemFailure(
                'An earlier restore was stopped partway, so no other one begins. The next start finishes it or takes it back. '
                . 'Its record is ' . $journal . '.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $refused = self::refusedSetAside($dbPath, $setAside);
        if ($refused !== null) {
            self::release($lock);

            return Result::invalidArgumentFailure($refused . ' The database is unchanged.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $recovery = self::recoveryPath($dbPath);
        $outgoing = self::identity($dbPath);
        // The incoming pages reach the disk before the journal does, so a journal that a start
        // finds describes a whole file, which is what lets the start finish the swap.
        self::syncToDisk($stagingPath);
        $record = self::journalOf($recovery, $stagingPath, $outgoing) + ['in_place' => true, 'landing' => $landing];
        if ($setAside !== []) {
            $record['set_aside'] = array_combine(array_map(basename(...), array_keys($setAside)), array_map(basename(...), $setAside));
        }
        if (!self::writeJournal($journal, $record)) {
            self::release($lock);

            return Result::fileSystemFailure(
                'Could not write ' . $journal . ', so the restore did not begin. The database is unchanged.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $along = array_diff_key($setAside, [$dbPath => true]);
        $moved = self::moveAlong($along);
        if ($moved !== null) {
            self::putAlongBack($along);
            @unlink($journal);
            self::release($lock);

            return Result::fileSystemFailure($moved . ' The database is unchanged.')->withCategory(LogCategory::forClass(self::class));
        }

        $swap = self::replaceDatabase($stagingPath, $dbPath, 'Database file replaced at ' . $dbPath . '.', '', $recovery, $setAside[$dbPath] ?? null);
        if ($swap->isFailure()) {
            self::putAlongBack($along);
        }
        if ($swap->isFailure() && self::outgoingIsOwed($dbPath, $recovery, $outgoing)) {
            self::release($lock);

            return $swap;
        }
        if ($swap->isFailure() || $landing === [] || !self::writeJournal($journal, ['landed' => true] + $record)) {
            @unlink($journal);
            self::release($lock);

            return $swap;
        }
        self::$inPlace[$dbPath] = $lock;

        return $swap;
    }

    /**
     * A dated `.set-aside-` name beside `$path` that nothing holds now, for a database that
     * {@see swapIntoPlace()} keeps.
     */
    public static function setAsidePathFor(string $path): string
    {
        return self::freeSetAsidePath($path);
    }

    /**
     * Why `$setAside` cannot go into a journal, or null when it can: each file is in the database's
     * folder, and each goes to a free `.set-aside-` name of its own.
     *
     * @param array<string, string> $setAside
     */
    private static function refusedSetAside(string $dbPath, array $setAside): ?string
    {
        foreach ($setAside as $path => $target) {
            if (dirname($path) !== dirname($dbPath) || dirname($target) !== dirname($dbPath)
                || !str_starts_with(basename($target), basename($path) . self::SET_ASIDE_INFIX)) {
                return 'Could not keep ' . $path . ' at ' . $target . ', because both must be in the folder of ' . $dbPath
                    . ' and the second must be a set-aside name of the first.';
            }
            if (file_exists($target) || file_exists($target . '-wal')) {
                return 'Could not keep ' . $path . ' at ' . $target . ', because that name is taken.';
            }
        }

        return null;
    }

    /**
     * Moves each file with its sidecars to its set-aside name, or says which one could not move.
     *
     * @param array<string, string> $along
     */
    private static function moveAlong(array $along): ?string
    {
        foreach ($along as $path => $target) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                if (file_exists($path . $suffix) && !@rename($path . $suffix, $target . $suffix)) {
                    return 'Could not move ' . $path . $suffix . ' aside to ' . $target . $suffix . '.';
                }
            }
        }

        return null;
    }

    /**
     * Moves each file {@see moveAlong()} moved back where nothing has taken its name since.
     *
     * @param array<string, string> $along
     */
    private static function putAlongBack(array $along): void
    {
        foreach ($along as $path => $target) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                clearstatcache(true, $target . $suffix);
                if (file_exists($target . $suffix) && !file_exists($path . $suffix)) {
                    @rename($target . $suffix, $path . $suffix);
                }
            }
        }
    }

    /**
     * The `set_aside` entry of a journal as full paths, with every entry that names a file
     * outside the database's folder or a name that is not its set-aside name left out.
     *
     * @param array<mixed> $journal
     * @return array<string, string>
     */
    private static function setAsideOf(string $dbPath, array $journal): array
    {
        $entries = is_array($journal['set_aside'] ?? null) ? $journal['set_aside'] : [];
        $folder = dirname($dbPath) . '/';
        $paths = [];
        foreach ($entries as $name => $target) {
            $name = (string) $name;
            if (!is_string($target) || $name === '' || $name !== basename($name) || $target !== basename($target)
                || !str_starts_with($target, $name . self::SET_ASIDE_INFIX)) {
                continue;
            }
            $paths[$folder . $name] = $folder . $target;
        }

        return $paths;
    }

    /** Ends a swap whose caller has applied everything it handed to {@see swapIntoPlace()}. */
    public static function finishInPlace(string $dbPath): void
    {
        if (!array_key_exists($dbPath, self::$inPlace)) {
            return;
        }
        // An emptied record is dropped by the next start, where the settings would go on again.
        $journal = self::journalPath($dbPath);
        if (!@unlink($journal)) {
            self::writeJournal($journal, []);
        }
        self::leaveToNextStart($dbPath);
    }

    /** Lets go of a landed swap whose caller stopped before it finished, and keeps its journal. */
    public static function leaveToNextStart(string $dbPath): void
    {
        self::release(self::$inPlace[$dbPath] ?? null);
        unset(self::$inPlace[$dbPath]);
    }

    /**
     * The swap lock held shared, once no start is landing a parked restore. Null where the lock
     * file cannot be opened, which goes on without it.
     *
     * @return resource|null
     */
    private static function holdShared(string $dbPath)
    {
        $lock = @fopen(self::applyLockPath($dbPath), 'c+e');
        if ($lock === false) {
            return null;
        }
        if (!flock($lock, LOCK_SH)) {
            fclose($lock);

            return null;
        }

        return $lock;
    }

    /** @param resource|null $lock */
    private static function release($lock): void
    {
        if (is_resource($lock)) {
            fclose($lock);
        }
    }

    /** Where a database waiting for the next boot is parked. */
    public static function pendingPath(string $dbPath): string
    {
        return $dbPath . self::PENDING_SUFFIX;
    }

    /** Where the config snapshot of a *pending* database waits, unapplied. */
    public static function pendingConfigPath(string $dbPath): string
    {
        return $dbPath . self::PENDING_CONFIG_SUFFIX;
    }

    /** Where a config snapshot waits once its database is live. */
    public static function applicableConfigPath(string $dbPath): string
    {
        return $dbPath . self::APPLICABLE_CONFIG_SUFFIX;
    }

    /** Where what each connection served before a *pending* restore waits. */
    public static function pendingServingPath(string $dbPath): string
    {
        return $dbPath . self::PENDING_SERVING_SUFFIX;
    }

    /** Where that file waits once its database is live. */
    public static function applicableServingPath(string $dbPath): string
    {
        return $dbPath . self::APPLICABLE_SERVING_SUFFIX;
    }

    /** The lock file {@see applyPending()} holds while it swaps a parked database in. */
    public static function applyLockPath(string $dbPath): string
    {
        return $dbPath . self::APPLY_LOCK_SUFFIX;
    }

    /** The record of a swap of a parked database that has not finished. */
    public static function journalPath(string $dbPath): string
    {
        return $dbPath . self::JOURNAL_SUFFIX;
    }

    /** The lock a boot holds while it applies what a landed restore brought. */
    public static function landedLockPath(string $dbPath): string
    {
        return $dbPath . self::LANDED_LOCK_SUFFIX;
    }

    /** Where the report of a *pending* restore waits, unannounced. */
    public static function pendingReportPath(string $dbPath): string
    {
        return $dbPath . self::PENDING_REPORT_SUFFIX;
    }

    /** Where that report waits once its database is live. */
    public static function applicableReportPath(string $dbPath): string
    {
        return $dbPath . self::APPLICABLE_REPORT_SUFFIX;
    }

    /**
     * Leaves the report of a restore that landed while the app was stopped, under its landed name.
     *
     * The recovery page and bin/restore-backup.php land a backup with no app to finish it. The
     * start that opens the database promotes the report, as it does for a parked restore.
     */
    public static function leaveLandedReport(string $dbPath, string $reportJson): bool
    {
        return $reportJson !== '' && self::write(self::applicableReportPath($dbPath), $reportJson);
    }

    /**
     * Writes a companion of a pending database, or clears an older one when there is none.
     *
     * An older companion is gone in every outcome, because a previous backup's settings on this
     * one's database, or a previous restore's numbers over it, is worse than none.
     */
    private static function write(string $path, string $contents): bool
    {
        if ($contents !== '') {
            (new PrivateDataFile())->createEmpty($path);
            if (@file_put_contents($path, $contents, LOCK_EX) === strlen($contents)) {
                return true;
            }
        }
        @unlink($path);

        return $contents === '';
    }

    /**
     * Removes a parked restore and everything parked with it, for a caller whose own restore
     * supersedes it.
     *
     * What is left of one it replaced goes first, because the next start would put that back.
     * Then the database goes. One that cannot be removed keeps its companions, because it still
     * lands at the next start and belongs with them.
     *
     * @return bool Whether no restore is parked any more.
     */
    public static function discardPending(string $dbPath): bool
    {
        $pending = self::pendingPath($dbPath);
        clearstatcache();
        foreach ([...array_keys(self::COMPANIONS), self::PENDING_SUFFIX] as $suffix) {
            $older = $dbPath . $suffix . self::OLDER_SUFFIX;
            if (is_file($older) && !@unlink($older)) {
                return false;
            }
        }
        if (is_file($pending) && !@unlink($pending)) {
            return false;
        }
        foreach (array_keys(self::COMPANIONS) as $suffix) {
            if (is_file($dbPath . $suffix)) {
                @unlink($dbPath . $suffix);
            }
        }

        return true;
    }

    /**
     * Says which parked restore waits now, so a Cancel never takes a newer one. Empty when none does.
     */
    public static function pendingId(string $dbPath): string
    {
        $pending = self::pendingPath($dbPath);
        $identity = self::identity($pending);

        return $identity === null ? '' : sha1($identity['size'] . ':' . $identity['mtime'] . ':' . self::inode($pending));
    }

    /**
     * Removes the parked restore `$parkedId` names, while no start is landing it.
     *
     * A start that lands one holds the lock exclusively, so this is refused meanwhile. A start
     * that comes while this holds it shared leaves the parked file and opens the database that
     * is there.
     *
     * @return Result<bool> Whether a restore was removed. False when none waits any more.
     */
    public static function cancelPending(string $dbPath, string $parkedId): Result
    {
        $lock = @fopen(self::applyLockPath($dbPath), 'c+e');
        if ($lock === false) {
            return Result::fileSystemFailure('Could not open ' . self::applyLockPath($dbPath) . ', so the restore still waits.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        try {
            if (!flock($lock, LOCK_SH | LOCK_NB)) {
                return Result::runtimeFailure('A start is putting the restore in place now, so it cannot be canceled.', LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            if (is_file(self::journalPath($dbPath))) {
                return Result::runtimeFailure('A restore was stopped partway, and the next start settles it, so nothing was canceled.', LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $waiting = self::pendingId($dbPath);
            if ($waiting === '') {
                return Result::successWithBool(false, 'No restore waits any more.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
            }
            if ($waiting !== $parkedId) {
                return Result::runtimeFailure('Another restore waits now, so it was not canceled.', LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            if (!self::discardPending($dbPath)) {
                return Result::fileSystemFailure('Could not remove ' . self::pendingPath($dbPath) . ', so the restore still waits.')
                    ->withCategory(LogCategory::forClass(self::class));
            }

            return Result::successWithBool(true, 'The restore that waited for the next start was canceled.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        } finally {
            fclose($lock);
        }
    }

    /**
     * Parks `$stagingPath` as the database to swap in at the next boot, with everything that
     * belongs with it, for when {@see swapIntoPlace()} was refused because something still holds
     * the live file.
     *
     * This rename works where the swap did not, because it targets a name nothing has open.
     * The live database is untouched until a process with no connections applies it. The database
     * is parked last, because a boot that lands it takes the companions it finds. An older parked
     * restore is moved aside first, and put back whole when this one cannot be parked.
     *
     * @param array<string, string> $companions Contents by {@see PENDING_CONFIG_SUFFIX} and its
     *                                          siblings, with '' for one that has none.
     * @return Result<list<string>> The pending suffixes of the companions that could not be written.
     */
    public static function park(string $stagingPath, string $dbPath, array $companions): Result
    {
        $lock = self::holdShared($dbPath);
        try {
            // A landed swap whose app died removes whatever is parked, so nothing parks over it.
            $journal = self::journalPath($dbPath);
            clearstatcache(true, $journal);
            if (is_file($journal)) {
                return Result::fileSystemFailure(
                    'An earlier restore was stopped partway, so no other one can wait. The next start finishes it or takes it back. '
                    . 'Its record is ' . $journal . '.',
                )->withCategory(LogCategory::forClass(self::class));
            }
            self::settleOlderParked($dbPath);
            $keeps = is_file(self::pendingPath($dbPath)) ? ' An earlier restore still waits for the next start.' : '';
            $aside = self::moveParkedAside($dbPath);
            if ($aside !== null) {
                self::settleOlderParked($dbPath);

                return Result::fileSystemFailure($aside . $keeps)->withCategory(LogCategory::forClass(self::class));
            }

            $unwritten = [];
            foreach (array_keys(self::COMPANIONS) as $suffix) {
                if (!self::write($dbPath . $suffix, $companions[$suffix] ?? '')) {
                    $unwritten[] = $suffix;
                }
            }
            $pending = self::pendingPath($dbPath);
            (new PrivateDataFile())->restrict($stagingPath);
            $parked = @rename($stagingPath, $pending);
            if (!$parked) {
                foreach (array_keys(self::COMPANIONS) as $suffix) {
                    self::write($dbPath . $suffix, '');
                }
            }
            // The older one goes where this one is parked, and comes back where it is not.
            self::settleOlderParked($dbPath);
            if (!$parked) {
                clearstatcache(true, $pending);

                return Result::fileSystemFailure(
                    'Could not park the incoming database at ' . $pending . '.' . (is_file($pending) ? $keeps : ''),
                )->withCategory(LogCategory::forClass(self::class));
            }

            return Result::successWithArray($unwritten, 'Incoming database parked for the next boot.', LogLevel::Verbose)
                ->withCategory(LogCategory::forClass(self::class));
        } finally {
            self::release($lock);
        }
    }

    /** Moves an older parked restore to its {@see OLDER_SUFFIX} names, or says why it could not. */
    private static function moveParkedAside(string $dbPath): ?string
    {
        $pending = self::pendingPath($dbPath);
        clearstatcache(true, $pending);
        if (!is_file($pending)) {
            return null;
        }
        foreach (array_keys(self::COMPANIONS) as $suffix) {
            $from = $dbPath . $suffix;
            $to = $from . self::OLDER_SUFFIX;
            if (is_file($from) ? !@rename($from, $to) : @file_put_contents($to, '') === false) {
                return 'Could not move ' . $from . ' aside to ' . $to . '.';
            }
        }
        $to = $pending . self::OLDER_SUFFIX;

        return @rename($pending, $to) ? null : 'Could not move ' . $pending . ' aside to ' . $to . '.';
    }

    /**
     * Ends a {@see park()} that stopped partway. The older restore goes once the newer one is
     * parked, and comes back whole where none is.
     */
    private static function settleOlderParked(string $dbPath): void
    {
        $pending = self::pendingPath($dbPath);
        $older = $pending . self::OLDER_SUFFIX;
        clearstatcache();
        $replaced = is_file($older) && is_file($pending);
        $settled = true;
        foreach (array_keys(self::COMPANIONS) as $suffix) {
            $path = $dbPath . $suffix;
            $kept = $path . self::OLDER_SUFFIX;
            if (!is_file($kept)) {
                continue;
            }
            if ($replaced) {
                $settled = @unlink($kept) && $settled;
            } elseif (@filesize($kept) === 0) {
                $settled = (!is_file($path) || @unlink($path)) && @unlink($kept) && $settled;
            } else {
                $settled = @rename($kept, $path) && $settled;
            }
        }
        // The database goes last, because it says which of the two the companions belong to. While
        // one of them could not be moved it stays, and the next call tries again.
        if (!$settled) {
            return;
        }
        if ($replaced) {
            @unlink($older);
        } elseif (is_file($older)) {
            @rename($older, $pending);
        }
    }

    /**
     * Swaps in a database parked by {@see park()}, when there is one, and first settles
     * a swap an earlier process died in.
     *
     * {@see \App\Kernel\Bootstrap} calls it before its startup check opens the file, which is
     * the only moment this process can promise it holds nothing, and
     * {@see \App\Core\Database\MainDatabase} calls it for a caller that boots without Bootstrap.
     * Every process and worker thread goes through it, so the swap holds
     * {@see applyLockPath()} and looks for the parked file again inside it. Whichever boots first
     * performs the swap, and the rest wait for it and find nothing to do. After a refused
     * attempt every caller opens the outgoing database, so each holds the lock shared and no
     * later caller attempts the swap until all of them have ended.
     *
     * A failure is reported, the pending file is left where it is, and the outgoing database
     * and its sidecars are put back. On Windows that is the ordinary case while another
     * process is up: the next boot tries again, and the live database is untouched meanwhile.
     *
     * `$secureOutgoing` backs the outgoing database up just before the swap, and says no when
     * another process still has it open. The swap does not begin without its yes.
     *
     * @param (\Closure(string): Result<OutgoingBackup>)|null $secureOutgoing Given the database path.
     * @return Result<null>|null Null when there was nothing pending, which is the normal boot, or
     *                           when this start already left the parked file for the next one.
     */
    public static function applyPending(string $dbPath, ?\Closure $secureOutgoing = null): ?Result
    {
        if (isset(self::$leftForNextStart[$dbPath])) {
            return null;
        }
        // The ordinary boot costs these three looks and a read of the folder, and takes no lock.
        // With no journal left, no swap names a staging copy as its incoming file, so a copy that
        // no running restore holds is one a killed restore left.
        if (!self::somethingPending($dbPath)) {
            self::deleteAbandonedStaging($dbPath);

            return null;
        }

        // The backup and the wait for another caller's can each outlast the limit of a request.
        $limit = (int) ini_get('max_execution_time');
        set_time_limit(0);
        try {
            $applied = self::applyPendingInTurn($dbPath, $secureOutgoing);
        } finally {
            set_time_limit($limit);
        }
        clearstatcache(true, self::journalPath($dbPath));
        if (!isset(self::$leftForNextStart[$dbPath]) && !is_file(self::journalPath($dbPath))) {
            self::deleteAbandonedStaging($dbPath);
        }

        return $applied;
    }

    /**
     * @param (\Closure(string): Result<OutgoingBackup>)|null $secureOutgoing
     * @return Result<null>|null
     */
    private static function applyPendingInTurn(string $dbPath, ?\Closure $secureOutgoing): ?Result
    {
        // A lock file that cannot be opened or locked applies unlocked, because refusing would
        // leave the restore parked on every boot over a permissions problem.
        $lock = @fopen(self::applyLockPath($dbPath), 'c+e');
        if ($lock === false) {
            return self::applyPendingHoldingTheLock($dbPath, $secureOutgoing);
        }

        $applied = null;
        $stillParked = false;
        $unsettled = false;
        for ($round = 1; ; $round++) {
            $heldByAnother = 0;
            $alone = flock($lock, LOCK_EX | LOCK_NB, $heldByAnother);
            if ($alone || $heldByAnother !== 1) {
                $applied = self::applyPendingHoldingTheLock($dbPath, $secureOutgoing);
                clearstatcache();
                $stillParked = is_file(self::pendingPath($dbPath));
                $unsettled = is_file(self::journalPath($dbPath));
                flock($lock, LOCK_UN);
            }

            // It waits here for a swap that is running, so this caller opens the database that
            // swap leaves. Held shared, it keeps every later caller from swapping it meanwhile.
            $shared = flock($lock, LOCK_SH);
            if (!self::somethingPending($dbPath)) {
                fclose($lock);

                // Another caller landed what was refused here, so there is no failure to report.
                return $stillParked && $applied?->isFailure() === true ? null : $applied;
            }
            // The process that was swapping died in it, so this one settles it. A journal this
            // caller could not settle is left for the next start, and so is one that a caller
            // holding the lock shared could not.
            if (!$shared || $unsettled || $round >= self::SETTLE_ROUNDS || !is_file(self::journalPath($dbPath))) {
                break;
            }
            flock($lock, LOCK_UN);
            usleep(random_int(1_000, 20_000));
        }
        self::$leftForNextStart[$dbPath] = $lock;

        return $applied;
    }

    /** Lets go of every lock {@see applyPending()} holds for this process, as its end does. */
    public static function resetForTests(): void
    {
        foreach (self::$leftForNextStart as $lock) {
            fclose($lock);
        }
        self::$leftForNextStart = [];
        foreach (self::$inPlace as $lock) {
            self::release($lock);
        }
        self::$inPlace = [];
        foreach (array_keys(self::$stagingHolds) as $stagingPath) {
            self::releaseStaging($stagingPath);
        }
    }

    /**
     * Whether a database is parked for this start, or a swap of one was cut short.
     *
     * @phpstan-impure
     */
    private static function somethingPending(string $dbPath): bool
    {
        clearstatcache(true, self::pendingPath($dbPath));
        clearstatcache(true, self::journalPath($dbPath));
        clearstatcache(true, self::pendingPath($dbPath) . self::OLDER_SUFFIX);

        return is_file(self::pendingPath($dbPath)) || is_file(self::journalPath($dbPath))
            || is_file(self::pendingPath($dbPath) . self::OLDER_SUFFIX);
    }

    /**
     * The swap and the promotions of {@see applyPending()}, run while its lock is held.
     *
     * @param (\Closure(string): Result<OutgoingBackup>)|null $secureOutgoing
     * @return Result<null>|null Null when another caller applied the parked database first.
     */
    private static function applyPendingHoldingTheLock(string $dbPath, ?\Closure $secureOutgoing): ?Result
    {
        // A record that was being written, which can hold the settings.
        if (is_file(self::journalPath($dbPath) . '.tmp')) {
            @unlink(self::journalPath($dbPath) . '.tmp');
        }
        self::settleOlderParked($dbPath);
        $settled = self::settleInterruptedSwap($dbPath);
        $pending = self::pendingPath($dbPath);
        clearstatcache(true, $pending);
        if ($settled?->isFailure() === true || !is_file($pending)) {
            return $settled;
        }

        $secured = OutgoingBackup::notNeeded();
        if ($secureOutgoing !== null) {
            $answer = $secureOutgoing($dbPath);
            if ($answer->isFailure()) {
                return Result::fileSystemFailure(
                    $answer->getMessage() . ' The restore waiting at ' . $pending . ' stays there, and the database is unchanged.',
                    $answer->getLogLevel(),
                )->withCategory(LogCategory::forClass(self::class));
            }
            $secured = $answer->getValue();
        }

        $recovery = self::recoveryPath($dbPath);
        $parked = self::parkedCompanions($dbPath);
        $journal = self::journalPath($dbPath);
        $outgoing = self::identity($dbPath);
        self::syncToDisk($pending);
        $recorded = self::writeJournal(
            $journal,
            self::journalOf($recovery, $pending, $outgoing)
            + ['parked' => $parked, 'keep' => $secured->keepsDatabase, 'backup' => $secured->name()],
        );
        if (!$recorded) {
            self::removeUnused($secured);

            return Result::fileSystemFailure(
                'Could not write ' . $journal . ', so the restore waiting at ' . $pending
                . ' stays there. The database is unchanged.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $keepAt = $secured->keepsDatabase && is_file($dbPath) ? self::freeSetAsidePath($dbPath) : null;
        $swap = self::replaceDatabase(
            $pending,
            $dbPath,
            'Applied the database restore that was waiting at boot.'
            . ($keepAt !== null ? ' The database it replaced could not be copied, so its file is kept at ' . $keepAt . '.' : ''),
            ' The restore waiting at ' . $pending
            . ' is applied the next time Tabularr starts with nothing else running.',
            $recovery,
            $keepAt,
        );
        if ($swap->isSuccess()) {
            self::promoteCompanions($dbPath, $parked);
            self::nameBackupInReport($dbPath, $secured->name());
        } else {
            self::removeUnused($secured);
        }
        if ($swap->isSuccess() || !self::outgoingIsOwed($dbPath, $recovery, $outgoing)) {
            @unlink($journal);
        }

        return $swap;
    }

    /** Names the backup of the replaced database in the landed report, which named an earlier one. */
    private static function nameBackupInReport(string $dbPath, string $name): void
    {
        $path = self::applicableReportPath($dbPath);
        if ($name === '' || !is_file($path)) {
            return;
        }
        $report = Json::decodeArrayOrEmpty((string) @file_get_contents($path));
        if ($report !== []) {
            self::writeJournal($path, [OutgoingBackup::REPORT_KEY => $name] + $report);
        }
    }

    /** Removes the backup of a database that was not replaced, so no refused start leaves one. */
    private static function removeUnused(OutgoingBackup $backup): void
    {
        if ($backup->path !== '' && is_file($backup->path)) {
            @unlink($backup->path);
        }
    }

    /**
     * What every journal holds, read before the first rename.
     *
     * @param array{size: int, mtime: int}|null $outgoing
     * @return array<string, mixed>
     */
    private static function journalOf(string $recovery, string $incoming, ?array $outgoing): array
    {
        return [
            'recovery' => basename($recovery),
            'from'     => basename($incoming),
            'outgoing' => $outgoing,
            'incoming' => self::identity($incoming),
            'inode'    => self::inode($incoming),
        ];
    }

    /**
     * Writes the journal, or the landed report, under its name once it is whole and on disk, so a
     * crash leaves all of it or none.
     *
     * @param array<mixed> $journal
     */
    private static function writeJournal(string $path, array $journal): bool
    {
        $json = (string) Json::encodeValue($journal);
        $temporary = $path . '.tmp';
        (new PrivateDataFile())->createEmpty($temporary);
        $handle = @fopen($temporary, 'wb');
        if ($handle === false) {
            return false;
        }
        $written = @fwrite($handle, $json) === strlen($json) && fflush($handle) && fsync($handle);
        fclose($handle);
        if ($written && @rename($temporary, $path)) {
            return true;
        }
        @unlink($temporary);

        return false;
    }

    /**
     * The size and time of a file, which a rename keeps and a write changes.
     *
     * @return array{size: int, mtime: int}|null Null when there is no such file.
     */
    private static function identity(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @stat($path);

        return $stat === false ? null : ['size' => $stat['size'], 'mtime' => $stat['mtime']];
    }

    /** The file's number on its disk, which a rename keeps, or 0 where the platform has none. */
    private static function inode(string $path): int
    {
        $stat = @stat($path);

        return $stat === false ? 0 : $stat['ino'];
    }

    /**
     * Whether `$recovery` holds a file the live database is still missing: the database itself,
     * or the `-wal` of the one in place.
     */
    private static function outgoingIsOwed(string $dbPath, string $recovery, mixed $outgoing): bool
    {
        $live = self::identity($dbPath);
        if ($live === null) {
            return is_file($recovery);
        }

        return $live === $outgoing && is_file($recovery . '-wal');
    }

    /**
     * Finishes or takes back a swap that its process died in.
     *
     * The rename that lands the swap consumes the incoming file, so a swap landed when that file
     * is gone and the live database is the one that came in. It still owes what belongs with it.
     * One inside the running app writes that it landed, because the app then goes on to write the
     * database. An incoming file that went any other way landed nothing, and lands now when
     * {@see finishable()} says nothing needs putting back. A swap that did not land gives the
     * outgoing files back, its `-wal` only while the main file is the one it was moved from,
     * because another database's `-wal` truncates the one it is replayed into. The journal stays
     * while the live database is still missing one of them.
     *
     * @return Result<null>|null Null when there was nothing to settle, or it was taken back.
     */
    private static function settleInterruptedSwap(string $dbPath): ?Result
    {
        $path = self::journalPath($dbPath);
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return Result::fileSystemFailure('Could not read ' . LogText::path($path) . ', so no waiting restore is applied.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $journal = Json::decodeArrayOrEmpty($raw);
        $name = is_string($journal['recovery'] ?? null) ? $journal['recovery'] : '';
        $from = is_string($journal['from'] ?? null) ? $journal['from'] : '';
        if (preg_match('/^' . preg_quote(basename($dbPath), '/') . '\.swap-[0-9a-f]{12}$/', $name) !== 1
            || $from !== basename($from) || !str_starts_with($from, basename($dbPath) . '.')) {
            // The journal is written whole, so this is no journal of a swap.
            @unlink($path);

            return null;
        }
        $recovery = dirname($dbPath) . '/' . $name;
        $incomingPath = dirname($dbPath) . '/' . $from;
        $kept = self::setAsideOf($dbPath, $journal);
        $mainKey = dirname($dbPath) . '/' . basename($dbPath);
        $keptAt = $kept[$mainKey] ?? null;
        unset($kept[$mainKey]);

        clearstatcache();
        $incoming = $journal['incoming'] ?? null;
        $landed = ($journal['landed'] ?? false) === true || ($incoming !== null && self::identity($dbPath) === $incoming
            && self::inode($dbPath) === ($journal['inode'] ?? null) && !is_file($incomingPath) && !self::sameFile($recovery, $dbPath));
        if (!$landed && self::finishable($dbPath, $journal, $recovery, $incomingPath)) {
            $landed = @rename($incomingPath, $dbPath);
        }
        if ($landed) {
            if (($journal['in_place'] ?? false) === true) {
                self::landWithoutItsApp($dbPath, is_array($journal['landing'] ?? null) ? $journal['landing'] : []);
            } else {
                $parked = is_array($journal['parked'] ?? null) ? $journal['parked'] : [];
                self::promoteCompanions($dbPath, array_values(array_filter($parked, is_string(...))));
                self::nameBackupInReport($dbPath, is_string($journal['backup'] ?? null) ? $journal['backup'] : '');
            }
            // A swap that named where the outgoing database goes may have moved part of it there already.
            $setAside = $keptAt ?? (($journal['keep'] ?? false) === true ? self::freeSetAsidePath($dbPath) : null);
            foreach (['', '-wal', '-shm'] as $suffix) {
                if (!is_file($recovery . $suffix)) {
                    continue;
                }
                if ($setAside === null) {
                    @unlink($recovery . $suffix);
                } else {
                    @rename($recovery . $suffix, $setAside . $suffix);
                }
            }
            @unlink($path);

            return Result::success('Finished the database restore an earlier start was stopped in.', LogLevel::Info)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if (is_file($recovery)) {
            if (self::sameFile($recovery, $dbPath)) {
                @unlink($recovery);
            } elseif (!is_file($dbPath) || self::sameFile($dbPath, $incomingPath)) {
                @rename($recovery, $dbPath);
            }
        }
        $outgoing = $journal['outgoing'] ?? null;
        if ($outgoing !== null && self::identity($dbPath) === $outgoing) {
            foreach (['-wal', '-shm'] as $suffix) {
                if (is_file($recovery . $suffix) && !file_exists($dbPath . $suffix)) {
                    @rename($recovery . $suffix, $dbPath . $suffix);
                }
            }
        }
        // The databases that moved aside with a swap that did not land go back with it.
        self::putAlongBack($kept);
        if (self::outgoingIsOwed($dbPath, $recovery, $outgoing)) {
            return Result::fileSystemFailure(
                'A database restore was stopped partway, and the files of the database it was replacing could not be put back. '
                . 'They remain at ' . $recovery . '*, and the next start tries again.',
            )->withCategory(LogCategory::forClass(self::class));
        }
        @unlink($path);

        return null;
    }

    /**
     * Whether a swap stopped before its landing rename may still land, because nothing needs
     * putting back.
     *
     * That holds when the journal names no outgoing database, no recovery file and no sidecar
     * stands at either name, the database name holds nothing or an empty file, and the incoming
     * file is the one the journal describes, which was
     * synced before the journal was written. `bin/restore-backup.php` leaves this shape, because it
     * sets the damaged database aside first. A rename then leaves what a death one step later leaves.
     *
     * @param array<mixed> $journal
     */
    private static function finishable(string $dbPath, array $journal, string $recovery, string $incomingPath): bool
    {
        if (($journal['outgoing'] ?? null) !== null || !is_array($journal['incoming'] ?? null)) {
            return false;
        }
        clearstatcache();
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (file_exists($recovery . $suffix) || ($suffix !== '' && file_exists($dbPath . $suffix))) {
                return false;
            }
        }
        // An empty file at the name holds no database, as SQLite reads a file of no bytes.
        if (file_exists($dbPath) && (!is_file($dbPath) || filesize($dbPath) !== 0)) {
            return false;
        }

        return is_file($incomingPath) && self::identity($incomingPath) === $journal['incoming']
            && self::inode($incomingPath) === ($journal['inode'] ?? null);
    }

    /**
     * Leaves what a swap inside the app brought under its landed names, for the process that died
     * before it applied them. A restore parked earlier goes, as that process would have removed it.
     *
     * @param array<mixed> $landing
     */
    private static function landWithoutItsApp(string $dbPath, array $landing): void
    {
        self::discardPending($dbPath);
        foreach (self::COMPANIONS as $landed) {
            $contents = $landing[$landed] ?? '';
            self::write($dbPath . $landed, is_string($contents) ? $contents : '');
        }
    }

    /** Whether the two names are one file, as a hard link is. False when the platform cannot say. */
    private static function sameFile(string $a, string $b): bool
    {
        $first = @stat($a);
        $second = @stat($b);

        return $first !== false && $second !== false && $first['ino'] !== 0
            && $first['ino'] === $second['ino'] && $first['dev'] === $second['dev'];
    }

    /** A name of its own for the outgoing files of one swap. */
    private static function recoveryPath(string $dbPath): string
    {
        return $dbPath . '.swap-' . bin2hex(random_bytes(6));
    }

    /**
     * The pending suffixes of the companions parked beside `$dbPath` now.
     *
     * @return list<string>
     */
    private static function parkedCompanions(string $dbPath): array
    {
        return array_values(array_filter(
            array_keys(self::COMPANIONS),
            static fn(string $suffix): bool => is_file($dbPath . $suffix),
        ));
    }

    /**
     * Renames each parked companion to the name that says its database is live.
     *
     * It runs only after the swap landed, because nothing that reads a companion at boot can
     * tell that for itself. The settings are applied, and the report is shown, from that name
     * alone. A companion an older restore landed goes even when this one parked none, so its
     * settings never reach this database. One already renamed is left, which is what lets an
     * interrupted call run again.
     *
     * @param list<string> $parked The pending suffixes that were parked when the swap began.
     */
    private static function promoteCompanions(string $dbPath, array $parked): void
    {
        foreach (self::COMPANIONS as $pending => $landed) {
            $waiting = is_file($dbPath . $pending);
            if (!$waiting && in_array($pending, $parked, true)) {
                continue;
            }
            @unlink($dbPath . $landed);
            if ($waiting) {
                @rename($dbPath . $pending, $dbPath . $landed);
            }
        }
    }

    /**
     * Moves the database at `$dbPath` and its sidecars to a dated `.set-aside-` name beside it.
     *
     * Nothing is deleted, so a file SQLite refuses stays available to a recovery tool. A
     * refused rename puts back the files already moved, and the path is free only on success.
     *
     * @return Result<string> The set-aside path of the main file, or '' when there was none.
     */
    public static function setAside(string $dbPath): Result
    {
        $target = self::freeSetAsidePath($dbPath);
        $moved = [];
        foreach (['', '-wal', '-shm'] as $suffix) {
            $from = $dbPath . $suffix;
            if (!file_exists($from)) {
                continue;
            }
            $to = $target . $suffix;
            if (!@rename($from, $to)) {
                return self::restoreAfterFailure('Could not move ' . $from . ' aside to ' . $to . '.', $moved, '');
            }
            $moved[$from] = $to;
        }

        $kept = isset($moved[$dbPath]) ? $target : '';

        return Result::successWithString(
            $kept,
            $kept === '' ? 'There was no database file to set aside.' : 'Set the database aside at ' . $kept . '.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Moves a file that {@see setAside()} moved, and its sidecars, back to `$dbPath`, which a
     * choice that stopped partway uses to leave everything as it found it.
     *
     * @return Result<null>
     */
    public static function putBack(string $setAsidePath, string $dbPath): Result
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            $from = $setAsidePath . $suffix;
            if ($setAsidePath === '' || !file_exists($from)) {
                continue;
            }
            if (file_exists($dbPath . $suffix) || !@rename($from, $dbPath . $suffix)) {
                return Result::fileSystemFailure('Could not move ' . $from . ' back to ' . LogText::path($dbPath) . $suffix . ', so it is kept there.')
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Moved ' . LogText::path($setAsidePath) . ' back to ' . LogText::path($dbPath) . '.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The dated set-aside name for `$dbPath`, numbered when it is taken, because a rename onto an
     * earlier set-aside file replaces it on Linux.
     */
    private static function freeSetAsidePath(string $dbPath): string
    {
        $stamp = $dbPath . self::SET_ASIDE_INFIX . gmdate('Ymd-His');
        $target = $stamp;
        for ($n = 2; file_exists($target) || file_exists($target . '-wal'); $n++) {
            $target = $stamp . '-' . $n;
        }

        return $target;
    }

    /**
     * Runs the three steps the class docblock describes and rolls back a refused one.
     *
     * @param string $refusalHint Appended to a failure that put every outgoing file back.
     * @param string $recovery What the outgoing files are kept under, which the journal names.
     * @param string|null $keepAt Where a landed swap sets the outgoing files aside, or null when it deletes them.
     * @return Result<null>
     */
    private static function replaceDatabase(string $incoming, string $dbPath, string $message, string $refusalHint, string $recovery, ?string $keepAt = null): Result
    {
        (new PrivateDataFile())->restrict($incoming);
        self::syncToDisk($incoming);
        // Windows refuses a rename while any process has the database open, which is the normal
        // case there, and everything is back in place.
        $level = HostPlatform::current()->isWindows() ? LogLevel::Verbose : LogLevel::Error;
        $moved = [];
        foreach (['-wal', '-shm'] as $suffix) {
            $from = $dbPath . $suffix;
            if (!file_exists($from)) {
                continue;
            }
            $to = $recovery . $suffix;
            if (!@rename($from, $to)) {
                return self::restoreAfterFailure('Could not move ' . $from . ' aside to ' . $to . '.', $moved, $refusalHint, $level);
            }
            $moved[$from] = $to;
        }

        $linked = false;
        if (file_exists($dbPath)) {
            if (@link($dbPath, $recovery)) {
                $linked = true;
            } elseif (@rename($dbPath, $recovery)) {
                $moved[$dbPath] = $recovery;
            } else {
                return self::restoreAfterFailure('Could not keep ' . $dbPath . ' at ' . $recovery . '.', $moved, $refusalHint, $level);
            }
        }

        if (!@rename($incoming, $dbPath)) {
            $refused = 'Could not move the incoming database from ' . $incoming . ' into place at ' . $dbPath . '.';
            // The link is a second name for the database still in place, so it holds nothing
            // the path does not. One that cannot be removed is named and left.
            if ($linked && !@unlink($recovery)) {
                $refused .= ' A second name for the current database remains at ' . $recovery . '.';
            }

            return self::restoreAfterFailure($refused, $moved, $refusalHint, $level);
        }
        if ($linked) {
            $moved[$dbPath] = $recovery;
        }

        // An existing connection can recreate sidecars while the outgoing files move aside.
        $sidecarFailure = self::removeSidecars($dbPath);
        if ($sidecarFailure !== null) {
            // The incoming database returns to the caller's staging name before the outgoing
            // one replaces it, and a link keeps the path occupied while it does.
            if (!@link($dbPath, $incoming) && !@rename($dbPath, $incoming)) {
                return Result::fileSystemFailure(
                    'Could not remove the sidecar at ' . $sidecarFailure . '. Could not return the incoming database from '
                    . LogText::path($dbPath) . ' to ' . $incoming . '. The outgoing files remain at ' . implode(', ', $moved) . '.',
                )->withCategory(LogCategory::forClass(self::class));
            }

            return self::restoreAfterFailure('Could not remove the sidecar at ' . $sidecarFailure . '.', $moved, $refusalHint, $level);
        }

        $retained = [];
        foreach ($moved as $original => $saved) {
            if ($keepAt === null ? !@unlink($saved) : !@rename($saved, $keepAt . substr($original, strlen($dbPath)))) {
                $retained[] = $saved;
            }
        }
        if ($retained !== []) {
            $message .= ' Outgoing files remain at ' . implode(', ', $retained) . '.';
        }

        return Result::success($message, LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Puts the moved files back, newest first, and names every file a refused rename left.
     *
     * @param array<string, string> $moved Original paths mapped to recovery paths.
     * @param string $refusalHint Appended when every file was put back.
     * @param LogLevel $level What a refusal that put every file back logs at.
     * @return Result<never>
     */
    private static function restoreAfterFailure(string $message, array $moved, string $refusalHint, LogLevel $level = LogLevel::Error): Result
    {
        foreach (array_reverse($moved, true) as $original => $saved) {
            if (!@rename($saved, $original)) {
                return Result::fileSystemFailure(
                    $message . ' Could not restore ' . $saved . ' to ' . $original
                    . '. Recovery files remain at ' . implode(', ', $moved) . '.',
                )->withCategory(LogCategory::forClass(self::class));
            }
            unset($moved[$original]);
        }

        return Result::fileSystemFailure($message . ' The outgoing database and sidecars are restored.' . $refusalHint, $level)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** Writes a file's pages to the disk, so a power cut after the rename finds all of them. */
    private static function syncToDisk(string $path): void
    {
        $handle = @fopen($path, 'r+be');
        if ($handle !== false) {
            @fsync($handle);
            fclose($handle);
        }
    }

    /** Returns the first sidecar that cannot be removed, or null after cleanup. */
    private static function removeSidecars(string $dbPath): ?string
    {
        foreach (['-wal', '-shm'] as $suffix) {
            $path = $dbPath . $suffix;
            if (file_exists($path) && !@unlink($path)) {
                return $path;
            }
        }

        return null;
    }
}
