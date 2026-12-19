<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\FilesystemLink;
use App\Core\Files\PathAnswer;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TrashLocations;

/**
 * Finds files in a trash that no record names, and records or deletes the ones a person chose.
 *
 * Only a name that ends in {@see TrashDirectoryNames::SUFFIX} is the app's, because a
 * configured trash directory may also hold another program's recycle bin. A link is never
 * followed or touched, and a root that does not answer is left alone. A file an owed record
 * names belongs to a move still being recorded, so it is not found.
 *
 * Recording asks for the file the copy was. When exactly one soft-deleted row sits at the path
 * the trash layout implies, the copy becomes that row's trash record, so Restore puts it back.
 * Any other copy becomes a backup copy with the role {@see TrashCopyRole::FOUND}, which Settings,
 * Trash lists and Empty and retention reach.
 */
class UnrecordedTrashFinder
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TrashLocations $locations,
        private readonly LibraryRegistry $libraries,
        private readonly MediaFileLifecycleRepository $lifecycle,
        private readonly TrashCopyRepository $copies,
        private readonly WritePolicy $writePolicy,
        private readonly LoggerInterface $logger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Every trash root this install names that answers now: the configured directory and each
     * library's `.trash`, because a copy from before a directory was set stays where it went.
     *
     * @return array{roots: list<string>, silent: list<string>}
     */
    public function roots(): array
    {
        $candidates = [];
        $configured = $this->locations->configuredRoot();
        if ($configured !== '') {
            $candidates[PathNormalizer::onDiskKey($configured)] = $configured;
        }
        foreach ($this->libraries->getLibrariesAndWorkFolders() as $library) {
            foreach ($library->paths as $path) {
                $root = PathNormalizer::normalize($path->path) . '/' . TrashDirectoryNames::DIRECTORY;
                $candidates[PathNormalizer::onDiskKey($root)] = $root;
            }
        }
        $roots = [];
        $silent = [];
        foreach ($candidates as $root) {
            if ($this->locations->answerOf($root) !== PathAnswer::Answered) {
                $silent[] = $root;
                continue;
            }
            if (is_dir(WindowsLongPath::forPhp($root)) && !FilesystemLink::isLink($root)) {
                $roots[] = $root;
            }
        }

        return ['roots' => $roots, 'silent' => $silent];
    }

    /**
     * The copies under `$root` that no ledger and no owed record names.
     *
     * @return Result<list<string>>
     */
    public function unrecordedUnder(string $root): Result
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(WindowsLongPath::forPhp($root), \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($iterator as $entry) {
            $path = PathNormalizer::normalize(WindowsLongPath::fromPhp(Cast::toString($entry)));
            if (!TrashDirectoryNames::isTrashedCopy($path) || is_link(WindowsLongPath::forPhp($path)) || !is_file(WindowsLongPath::forPhp($path))) {
                continue;
            }
            $known = $this->isKnown($path);
            if ($known->isFailure()) {
                return $known;
            }
            if ($known->getValue() === 0) {
                $found[] = $path;
            }
        }
        sort($found);

        return Result::successWithArray($found, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records one found copy, as its file's trash record when one row is the file it was.
     *
     * @return Result<bool> True when it became a file's trash record, false for a backup copy.
     */
    public function record(string $path, string $root, int $jobId, string $taskKey): Result
    {
        $row = $this->formerFileOf($path, $root);
        if ($row->isFailure()) {
            return $row;
        }
        [$mediaFileId, $original] = $row->getValue();
        if ($mediaFileId > 0) {
            $recorded = $this->lifecycle->recordFoundCopy($mediaFileId, $path);
            if ($recorded->isFailure()) {
                return $recorded;
            }
            $this->logger->info('Recorded ' . LogText::path($path) . ' as the trash copy of ' . $original . '.', LogCategory::forClass(self::class));

            return Result::successWithBool(true, '', LogLevel::Debug);
        }
        $written = $this->copies->record(0, $jobId, $taskKey, $path, [[
            'role'          => TrashCopyRole::FOUND,
            'filename'      => $path,
            'original_path' => null,
        ]], DbClock::now());
        if ($written->isFailure()) {
            return $written;
        }
        $this->logger->info('Recorded ' . LogText::path($path) . ' as a copy found in the trash.', LogCategory::forClass(self::class));

        return Result::successWithBool(false, '', LogLevel::Debug);
    }

    /**
     * Deletes one found copy, only while it is still a file in its root that no record names
     * and Library Access lets the app write in that root, as Empty Trash asks.
     *
     * @return Result<bool> True when it was deleted, false when a record names it now.
     */
    public function delete(string $path, string $root): Result
    {
        $landing = PathNormalizer::landingPath($path);
        if (is_link(WindowsLongPath::forPhp($path)) || $landing === false
            || !PathNormalizer::isAncestorOrEqualOnDisk($root, PathNormalizer::normalize($landing))) {
            return Result::fileSystemFailure('The copy is not a file in the trash, so it was left: ' . LogText::path($path));
        }
        $verdict = $this->writePolicy->verdictFor($root);
        if (!$verdict->allowed) {
            return Result::fileSystemFailure($verdict->message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $known = $this->isKnown($path);
        if ($known->isFailure()) {
            return $known;
        }
        if ($known->getValue() === 1) {
            return Result::successWithBool(false, 'A record names the copy now, so it was left: ' . LogText::path($path), LogLevel::Debug);
        }
        if (!@unlink(WindowsLongPath::forPhp($path)) && is_file(WindowsLongPath::forPhp($path))) {
            return Result::fileSystemFailure('Could not delete ' . LogText::path($path) . '.');
        }
        $this->logger->info('Deleted ' . LogText::path($path) . ', which was in the trash with no record.', LogCategory::forClass(self::class));

        return Result::successWithBool(true, '', LogLevel::Debug);
    }

    /** @return Result<int> 1 when a ledger or an owed record names the path. */
    private function isKnown(string $path): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM media_file_trash_entries WHERE trashed_path = :path AND deleted_at IS NULL)
                 OR EXISTS (SELECT 1 FROM task_trash_copies WHERE trash_path = :path)
                 OR EXISTS (SELECT 1 FROM scan_owed_work_items WHERE reason = \'trash-record\' AND subject_path = :path)',
            [':path' => [$path, SQLITE3_TEXT]],
            'trash copy known',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The one soft-deleted row at a path the trash layout implies for the copy, and that path,
     * or 0 and '' when none or more than one is.
     *
     * The copy sits at `{root}/{task}/{title}/...` or `{root}/{title}/...`, with a counter such as
     * `_1` before the extension when a name was taken.
     *
     * @return Result<array{0: int, 1: string}>
     */
    private function formerFileOf(string $path, string $root): Result
    {
        $relative = substr($path, strlen(rtrim($root, '/')) + 1);
        $relative = substr($relative, 0, -strlen(TrashDirectoryNames::SUFFIX));
        $tails = [$relative];
        $slash = strpos($relative, '/');
        if ($slash !== false) {
            $tails[] = substr($relative, $slash + 1);
        }
        foreach ($tails as $tail) {
            $uncounted = (string) preg_replace('/_\d+(\.[^.\/]+)$/', '$1', $tail);
            if ($uncounted !== $tail) {
                $tails[] = $uncounted;
            }
        }

        $matches = [];
        foreach ($this->libraries->getLibrariesAndWorkFolders() as $library) {
            foreach ($library->paths as $libraryPath) {
                $base = PathNormalizer::normalize($libraryPath->path);
                foreach (array_unique($tails) as $tail) {
                    foreach ([$base . '/' . $tail, dirname($base) . '/' . $tail] as $candidate) {
                        $found = $this->runner->fetchAll(
                            'SELECT id FROM media_files WHERE file_path = :path AND deleted_at IS NOT NULL',
                            [':path' => [$candidate, SQLITE3_TEXT]],
                            'former file of a found trash copy',
                            LogCategory::forClass(self::class),
                        );
                        if ($found->isFailure()) {
                            return $found;
                        }
                        foreach ($found->getValue() as $row) {
                            $matches[RowCast::int($row['id'] ?? 0)] = $candidate;
                        }
                    }
                }
            }
        }

        return Result::successWithArray(count($matches) === 1 ? [array_key_first($matches), reset($matches)] : [0, ''], '', LogLevel::Debug);
    }
}
