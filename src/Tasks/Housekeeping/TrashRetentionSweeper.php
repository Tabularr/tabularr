<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\PathAnswer;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TrashLocations;
use App\Library\Cleanup\TrashRootJudgment;
use App\Library\Files\TrashCopyAdopter;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashRemovalReason;

/**
 * Expires trashed files once they are older than `tasks.trash.retention_days`.
 *
 * It is disabled by default, at 0 days. Trash is the undo button for every destructive
 * thing this app does, and an upgrade that started emptying it on its own would be an
 * upgrade that ate someone's only copy of a file. The user turns it on deliberately, in
 * Settings, Trash.
 *
 * The one design rule is that this never walks a trash directory. A configured trash root
 * is shared: Sonarr keeps `Trash/Sonarr`, Radarr keeps `Trash/Radarr`, and users park
 * backups and test folders beside them. A sweep that walked the tree looking for files older
 * than N days would be one mis-scoped glob or one followed symlink away from deleting an
 * unrelated application's data, or a backup that exists precisely because it must not be
 * lost.
 *
 * It therefore works only from the two ledgers that record what this app put there, both in
 * the main database. `media_file_trash_entries` holds `trashed_path`, the absolute destination
 * recorded at the moment a media file was moved to trash, aged by the owning
 * `media_files.deleted_at`, or by the entry's own `trashed_at` once a purge removed that row.
 * `task_trash_copies` holds one row per backup copy a run made,
 * covering pre-clean originals, converted and cleaned sidecars and fixed audio, aged by its
 * `created_at`.
 *
 * A file this app never created cannot appear in either, so it cannot be deleted here. That
 * is a stronger guarantee than any exclusion list, because it does not depend on anyone
 * maintaining the list.
 *
 * It does not touch media identity. Expiring a trash copy is not a purge: the soft-deleted
 * `media_files` row and its chain through `media_titles`, `media_volumes`, `media_entries`,
 * `media_entry_items` and `media_items` are left as they are, per docs/MEDIA_IDENTITY.md.
 * The `media_file_trash_entries` row is only marked, with `deleted_at` and a
 * {@see \App\Library\Files\TrashRemovalReason}, and only after its file is gone, so
 * the restore UI stops offering a restore that could not succeed while the app still
 * remembers the file was once trashed. Settings, Trash is the one reader that shows marked
 * rows. {@see \App\Library\Restore\TrashSourceResolver} already treats a recorded path
 * whose file has vanished as not restorable, so this is a state it handles today.
 *
 * The two markings this pass writes are distinct facts and are recorded as such. `expired`
 * means this sweep unlinked the copy. `missing` means the copy was already gone, so nothing
 * this app did removed those bytes. A row whose `unlink()` fails is left untouched, because
 * the pointer is still true and the next pass retries it. Every file call opens the device
 * spelling {@see WindowsLongPath::forPhp()} gives, because a share path past MAX_PATH answers no
 * plain call and would read as gone.
 *
 * Each row is gated on its own trash root existing, which {@see TrashLocations::rootOf()}
 * reads from the recorded path: the configured directory, or the library `.trash` the copy
 * sits in. `missing` is a durable, user-visible claim, so it may only be written about a
 * directory this process can see. Every root sits on the media filesystem, which is the
 * mount that goes away, and an unreachable root makes every `is_file()` under it false at
 * once, which would mark every due row in it `missing` in a single sweep. Each root is
 * stat'ed once per pass, and an unreachable one leaves its rows untouched while the
 * reachable ones expire. A row whose path is under no recognized root, such as one recorded
 * under a `trash_dir` that has since been re-pointed, is skipped and counted rather than
 * guessed at.
 *
 * A copy recorded under a root this pass does not recognize is counted and reported, never
 * deleted. Backups recorded before trash copies moved into per-title subfolders stored a bare
 * filename, which names no one file, so R38 did not carry them over and the files themselves
 * are a one-time manual cleanup.
 *
 * Each pass first rewrites a copy path R38 carried over relative to the trash directory as an
 * absolute one, whether or not retention is on, so the record stops depending on that setting,
 * and then runs {@see TrashCopyAdopter}, which records the copies only the event log still names.
 *
 * It owns no cadence. The Clean Up Tabularr Data schedule triggers {@see run()}.
 */
class TrashRetentionSweeper
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /**
     * The roots whose missing copies this pass kept and logged, by root key.
     *
     * @var array<string, true>
     */
    private array $keptRoots = [];

    public function __construct(
        MainDatabase                        $mainDatabase,
        private readonly TrashLocations        $locations,
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly DirectoryTools        $directoryTools,
        private readonly WritePolicy           $writePolicy,
        private readonly LoggerInterface       $logger,
        SqliteRunnerFactory                    $sqliteRunnerFactory,
        private readonly ResultHandler         $resultHandler,
        private readonly TrashCopyRepository   $trashCopies,
        private readonly TrashCopyAdopter      $adopter,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * @return Result<int> files deleted from the trash
     */
    public function run(): Result
    {
        $this->trashCopies->absolutizeRecordedPaths()->log($this->resultHandler, __METHOD__);
        $this->adopter->run()->log($this->resultHandler, __METHOD__);

        $retentionDays = $this->readRetentionDays();
        if ($retentionDays <= 0) {
            return Result::successWithInt(
                0,
                'Trash retention is disabled (0 days).',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $roots = [];
        $this->keptRoots = [];
        $unresolvable = 0;

        $cutoff = DbClock::fromTimestamp(time() - $retentionDays * 86400);
        $this->logger->debug('Expiring trash older than ' . CountFormatter::withNoun($retentionDays, 'day', 'days') . ' (cutoff=' . $cutoff . ').', LogCategory::forClass(self::class));

        $mediaResult = $this->expireTrashedMediaFiles($cutoff, $roots, $unresolvable);
        if ($mediaResult->isFailure()) {
            return $mediaResult;
        }

        $backupResult = $this->expireBackupCopies($cutoff, $roots, $unresolvable);
        if ($backupResult->isFailure()) {
            return $backupResult;
        }

        $deleted = $mediaResult->getValue() + $backupResult->getValue();
        if ($unresolvable > 0) {
            $this->logger->notice('Skipped ' . $unresolvable . ' trash copies outside a recognized root or recorded without an exact path.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($deleted, sprintf(
            'Expired %s older than %s '
            . '(%s, %s).',
            CountFormatter::withNoun($deleted, 'trashed file', 'trashed files'),
            CountFormatter::withNoun($retentionDays, 'day', 'days'),
            CountFormatter::withNoun($mediaResult->getValue(), 'media file', 'media files'),
            CountFormatter::withNoun($backupResult->getValue(), 'backup copy', 'backup copies'),
        ), $deleted > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The first ledger, holding media files moved to trash by a delete.
     *
     * It uses `julianday()` rather than a string comparison. `deleted_at` has been written
     * in more than one format over this schema's life, and a lexical `<` on mixed formats
     * misclassifies rows without saying so. `julianday()` returns NULL for anything it
     * cannot parse, and `NULL < x` is NULL, so an unparseable timestamp keeps the file.
     * That is the safe direction for a deletion, and the reason not to rewrite this as a
     * plain compare.
     *
     * @param array<string, string|null> $roots
     * @return Result<int>
     */
    private function expireTrashedMediaFiles(string $cutoff, array &$roots, int &$unresolvable): Result
    {
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            // `mft.deleted_at IS NULL` is required because the ledger keeps rows whose copy
            // is already gone. Without it the sweep would re-stat and re-report every file
            // it has ever expired, on every pass.
            'SELECT /* bulk-read-allow: one row per trashed file past its retention, read by a housekeeping task */ mft.media_file_id AS media_file_id, mft.trashed_path AS trashed_path, mft.trash_volume AS trash_volume
               FROM media_file_trash_entries mft
               LEFT JOIN media_files mf ON mf.id = mft.media_file_id
              WHERE mft.deleted_at IS NULL
                AND (mf.id IS NULL OR mf.deleted_at IS NOT NULL)
                AND julianday(CASE WHEN mf.id IS NULL THEN mft.trashed_at ELSE mf.deleted_at END) < julianday(:cutoff)',
            [':cutoff' => [$cutoff, SQLITE3_TEXT]],
            'TrashRetentionSweeper select trashed media',
        );
        if ($rowsResult->isFailure()) {
            return Result::databaseFailure('Failed to read the trash ledger: ' . $rowsResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $deleted = 0;
        // The two collection reasons are kept apart because the ledger records which it
        // was. This sweep deleting the copy is a different fact from finding it already
        // gone, and Settings, Trash renders them differently, as "expired by retention" and
        // "removed outside the app".
        $expiredIds = [];
        $missingIds = [];

        foreach ($rowsResult->getValue() as $row) {
            $mediaFileId = Cast::toInt($row['media_file_id'] ?? 0);
            $path = trim(Cast::toString($row['trashed_path'] ?? ''));
            if ($mediaFileId < 1 || $path === '') {
                continue;
            }

            $trashDir = $this->usableRoot($path, $roots, $unresolvable);
            if ($trashDir === null || is_link(WindowsLongPath::forPhp($path))) {
                continue;
            }
            if (!$this->staysInRoot($path, $trashDir)) {
                $this->logger->warning('Refused trash copy outside its root: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }
            if (!is_file(WindowsLongPath::forPhp($path))) {
                // A root that stopped answering since the pass began took the copy with it,
                // so nothing is recorded and the rest of that root waits for the next pass.
                if (!$this->locations->stillAnswers($trashDir)) {
                    $this->markUnreachable($path, $roots);
                    continue;
                }
                if (!$this->onRecordedVolume($path, $trashDir, RowCast::nullableString($row['trash_volume'] ?? null))) {
                    continue;
                }
                // Already gone, emptied by hand or by a previous pass. Nothing this app did
                // removed those bytes, and the ledger says so.
                $missingIds[] = $mediaFileId;
                continue;
            }

            if (@unlink(WindowsLongPath::forPhp($path))) {
                $deleted++;
                $expiredIds[] = $mediaFileId;
                // The title (and season) folder this file was alone in is now empty, and
                // nothing else would ever collect it.
                $this->directoryTools->pruneEmptyParents($path, $trashDir);
                $this->logger->debug('Expired trashed media file: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }

            // This row stays in the ledger deliberately. The file is still there, so the
            // pointer is still true and the next pass retries it.
            $this->logger->warning('Could not delete trashed file: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        foreach ([TrashRemovalReason::EXPIRED => $expiredIds, TrashRemovalReason::MISSING => $missingIds] as $reason => $ids) {
            if ($ids === []) {
                continue;
            }
            $markResult = $this->markTrashPointersRemoved($ids, $reason);
            if ($markResult->isFailure()) {
                return $markResult;
            }
        }

        return Result::successWithInt($deleted, 'Media trash pass complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Mark `media_file_trash_entries` rows whose bytes are gone, recording when and why.
     *
     * The row survives its copy and carries `deleted_at` and `deleted_reason`. Every
     * restore surface guards on `deleted_at IS NULL`, so a marked row is as absent there as
     * a deleted one would be, and Settings, Trash can still say what happened. Deleting the
     * row instead would throw away the one record that the file had ever been in the trash,
     * leaving a user hunting for a vanished file with no answer from anywhere.
     *
     * This writes to the side table alone. The `media_files` row keeps its `deleted_at` and
     * its place in the identity chain, as the class docblock says.
     *
     * @param list<int> $mediaFileIds
     * @return Result<null>
     */
    private function markTrashPointersRemoved(array $mediaFileIds, string $reason): Result
    {
        $now = DbClock::now();

        foreach (array_chunk($mediaFileIds, SettingsRegistry::TRASH_RECORD_DELETE_CHUNK) as $chunk) {
            $run = SqlFragment::positional(count($chunk));
            $stmt = $this->db->prepare(
                "UPDATE media_file_trash_entries
                    SET deleted_at = ?, deleted_reason = ?
                  WHERE media_file_id IN ({$run->sql})",
            );
            if ($stmt === false) {
                return Result::databaseFailure('Failed to prepare trash-pointer marking: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            $stmt->bindValue(1, $now, SQLITE3_TEXT);
            $stmt->bindValue(2, $reason, SQLITE3_TEXT);
            foreach ($chunk as $index => $id) {
                $stmt->bindValue($index + 3, $id, SQLITE3_INTEGER);
            }
            if ($this->sqliteStatementRunner->executeWrite($stmt, 'TrashRetentionSweeper mark trash pointers removed') === false) {
                return Result::databaseFailure('Failed to mark trash pointers removed: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success(
            'Marked ' . CountFormatter::withNoun(count($mediaFileIds), 'trash pointer', 'trash pointers') . ' as ' . $reason . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The second ledger, the backup copies runs recorded in `task_trash_copies`. A copy that is
     * gone afterwards, deleted here or already missing, loses its row. One that stays keeps it,
     * so the next pass retries it.
     *
     * @param array<string, string|null> $roots
     * @return Result<int>
     */
    private function expireBackupCopies(string $cutoff, array &$roots, int &$unresolvable): Result
    {
        $rowsResult = $this->trashCopies->createdBefore($cutoff);
        if ($rowsResult->isFailure()) {
            return Result::databaseFailure('Failed to read the backup ledger: ' . $rowsResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $deleted = 0;
        $gone = [];

        foreach ($rowsResult->getValue() as $copy) {
            $path = $this->locations->recordedPath($copy->trashPath);
            if ($path === null) {
                $unresolvable++;
                continue;
            }
            $trashDir = $this->usableRoot($path, $roots, $unresolvable);
            if ($trashDir === null || is_link(WindowsLongPath::forPhp($path))) {
                continue;
            }
            if (!$this->staysInRoot($path, $trashDir)) {
                $this->logger->warning('Refused backup outside its trash root: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }
            if (!is_file(WindowsLongPath::forPhp($path))) {
                if (!$this->locations->stillAnswers($trashDir)) {
                    $this->markUnreachable($path, $roots);
                    continue;
                }
                if (!$this->onRecordedVolume($path, $trashDir, $copy->trashVolume)) {
                    continue;
                }
                $gone[] = $copy->id;
                continue;
            }

            if (@unlink(WindowsLongPath::forPhp($path))) {
                $deleted++;
                $gone[] = $copy->id;
                $this->directoryTools->pruneEmptyParents($path, $trashDir);
                $this->logger->debug('Expired backup copy: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }

            $this->logger->warning('Could not delete backup copy: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        if ($gone !== []) {
            $cleared = $this->trashCopies->delete($gone);
            if ($cleared->isFailure()) {
                return $cleared;
            }
        }

        return Result::successWithInt($deleted, 'Backup-copy pass complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a copy missing from `$trashDir` is missing from the volume it was trashed on, so
     * the pass may record it gone.
     *
     * A root that answers from another volume, as when another disk took a drive letter or a
     * share's leftover mount point holds a `.trash`, says nothing about a copy on the volume that
     * went away. Nor does a root whose copy has no recorded volume. Either copy keeps its record,
     * and the first one of each root logs.
     *
     * The volume is read for each missing copy, after the copy was found missing. A share that
     * unmounts during the pass leaves its mount point, and a `.trash` left in it answers from
     * the disk below, so a volume read earlier in the pass would vouch for that folder.
     */
    private function onRecordedVolume(string $path, string $trashDir, ?string $recorded): bool
    {
        $key = PathNormalizer::onDiskKey($trashDir);
        if (TrashRootJudgment::onRecordedVolume($recorded, $this->locations->volumeOf($trashDir))) {
            return true;
        }
        if (!isset($this->keptRoots[$key])) {
            $this->keptRoots[$key] = true;
            $this->logger->notice(sprintf(
                $recorded === null
                    ? 'A trash copy missing under %s keeps its record, because no record says which drive it was trashed on: %s'
                    : 'A trash copy missing under %s keeps its record, because that folder is now on another drive than the one it was trashed on: %s',
                LogText::path($trashDir),
                LogText::path($path),
            ), LogCategory::forClass(self::class));
        }

        return false;
    }

    /**
     * Records the root holding `$path` as unreachable for the rest of the pass.
     *
     * @param array<string, string|null> $roots
     */
    private function markUnreachable(string $path, array &$roots): void
    {
        $root = $this->locations->rootOf($path);
        if ($root === null) {
            return;
        }
        $this->logger->warning('Trash folder stopped answering during the sweep (' . $root . '). Its copies are left '
            . 'for the next pass.', LogCategory::forClass(self::class));
        $roots[PathNormalizer::onDiskKey($root)] = null;
    }

    /**
     * The real path of the root holding `$path` when this pass may change it, else null.
     *
     * The answer is memoized per root in `$roots` for the pass, so an offline share costs one
     * bounded question and one warning however many rows it holds. Clean Up Tabularr Data already waits
     * for every library folder through {@see TrashRootWait}, and this question covers a root no
     * library names, which nothing waits for. Library access is asked here too, once
     * per root. The trash holds the user's files, and deleting them on a retention timer is
     * exactly the kind of file change the setting exists to stop. It is a chosen state rather
     * than an event, so that line is a notice and stays off the Events page.
     *
     * @param array<string, string|null> $roots
     */
    private function usableRoot(string $path, array &$roots, int &$unresolvable): ?string
    {
        $root = $this->locations->rootOf($path);
        if ($root === null) {
            $unresolvable++;
            return null;
        }
        $key = PathNormalizer::onDiskKey($root);
        if (array_key_exists($key, $roots)) {
            return $roots[$key];
        }
        $answer = $this->locations->answerOf($root);
        if ($answer === PathAnswer::Silent) {
            $this->logger->warning('Trash folder does not answer (' . $root . '). Its copies are left for the next pass.', LogCategory::forClass(self::class));
            return $roots[$key] = null;
        }
        if ($answer === PathAnswer::Unchecked) {
            // The poller logged the start it gave up on, and the root is not to blame.
            return $roots[$key] = null;
        }
        $resolved = PathNormalizer::landingPath($root);
        if ($resolved === false || !is_dir(WindowsLongPath::forPhp($resolved))) {
            $this->logger->warning('Trash folder is not reachable (' . $root . '). The sweep is skipped, so nothing is '
                . 'recorded as removed on the strength of an unmounted disk.', LogCategory::forClass(self::class));
            return $roots[$key] = null;
        }
        // Both names are asked, because a library's access is found by its configured spelling
        // and the landing of a mapped or substituted drive spells another.
        foreach ([$root, $resolved] as $spelling) {
            $verdict = $this->writePolicy->verdictFor($spelling);
            if ($verdict->isRefused()) {
                $this->logger->notice('Trash retention skipped this pass: ' . $verdict->message, LogCategory::forClass(self::class));
                return $roots[$key] = null;
            }
        }
        return $roots[$key] = $resolved;
    }

    /**
     * Whether `$path` lands inside `$trashDir`, or is not there at all, which the caller then
     * reads as missing. A copy whose landing cannot be named does not stay in its root.
     */
    private function staysInRoot(string $path, string $trashDir): bool
    {
        $resolved = PathNormalizer::landingPath($path);
        if ($resolved === false) {
            return !file_exists(WindowsLongPath::forPhp($path));
        }

        return PathNormalizer::isAncestorOrEqualOnDisk($trashDir, $resolved);
    }

    /**
     * `tasks.trash.retention_days`, where 0 means disabled.
     *
     * It deliberately avoids the `$value > 0 ? $value : default` shape the other pruners
     * use. That treats 0 as unset and substitutes the default, which for a key whose
     * purpose is an off switch would make the off switch unreachable.
     */
    private function readRetentionDays(): int
    {
        $result = $this->appSettingsRepository->getByKey('tasks.trash.retention_days');
        $this->resultHandler->log($result, __METHOD__);
        if ($result->isFailure()) {
            return SettingsRegistry::defaultInt('tasks.trash.retention_days');
        }

        $row = $result->getValue();
        if (!is_array($row) || !array_key_exists('value', $row) || $row['value'] === null) {
            return SettingsRegistry::defaultInt('tasks.trash.retention_days');
        }

        return max(0, Cast::toInt($row['value']));
    }
}
