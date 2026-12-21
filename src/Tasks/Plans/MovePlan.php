<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * Plan for the Move Files task: move a set of files into one destination directory,
 * keeping each file's basename. {@see CopyPlan} uses the same shape for Copy Files.
 *
 * ```jsonc
 * { "version": 1, "destination_dir": "D:/Media/Movies/X (2020)",
 *   "ask_connections_to_rescan": true,
 *   "entries": [ { "media_file_id": 123, "path": "D:/Downloads/a.mkv" } ] }
 * ```
 *
 * A folder move or rename is expanded into per-file entries whose `new_path` is the
 * pre-computed structure-preserving destination. `prune_roots` lists the source folders
 * whose emptied subtree is removed after the batch. `take_sidecars`, on unless a plan turns it
 * off, moves each video's subtitles and other sidecars with it.
 *
 * A plan with `undo_of` set moves the files of an earlier run back to the folders they came from,
 * which is the Undo of Move Files and of Import Files. Its `made_folders` names the folders that run
 * made, and the undo removes those alone once they are empty, in place of the emptied subtree of
 * each of its `prune_roots`.
 *
 * An undo plan that says {@see READS_MOVES_AT_START} has no entries yet: the run reads them from the
 * undone run's list of moves when it starts, see {@see \App\Tasks\User\Rename\MoveBackPlan}, so
 * the request that starts the undo does not hold one entry for each file.
 *
 * A run of Move Files reads the entries a page at a time from the rows of `job_plan_entries`, see
 * {@see PlanReadInPagesInterface}, and the plan it holds has none.
 */
final readonly class MovePlan implements PlanReadInPagesInterface, WritesIntoFolder
{
    /** The key of an undo plan whose run reads its entries from the undone run's moves when it starts. */
    public const string READS_MOVES_AT_START = 'reads_moves_at_start';

    /**
     * @param list<FileOpEntry> $entries
     * @param list<string> $pruneRoots source folder paths whose empty subdirs are removed after the batch
     */
    private function __construct(
        public string $destinationDir,
        public bool   $askConnections,
        public bool   $takeSidecars,
        public array  $pruneRoots,
        private array $entries,
        /** The run this plan undoes, or 0. */
        public int    $undoOf = 0,
        /** @var list<string>|null The folders the undone run made, which alone the undo removes once they are empty, or null for a plan that undoes no run. */
        public ?array $madeFolders = null,
        /** Whether the run reads the entries of this undo plan from the undone run's moves when it starts. */
        public bool $readsMovesAtStart = false,
    ) {}

    /**
     * Whether a raw plan is an undo plan whose run reads its entries when it starts.
     *
     * @param array<string, mixed> $raw
     */
    public static function readsMovesAtStart(array $raw): bool
    {
        return Cast::toBool($raw[self::READS_MOVES_AT_START] ?? false) && Cast::toInt($raw['undo_of'] ?? 0) > 0;
    }

    #[\Override]
    public static function fromArray(array $raw): Result
    {
        return self::build($raw, withEntries: true);
    }

    #[\Override]
    public static function withoutEntriesFromArray(array $raw): Result
    {
        return self::build($raw, withEntries: false);
    }

    #[\Override]
    public static function entriesFromArray(array $rawEntries): Result
    {
        return PlanValidation::parseFileOpEntries(['version' => 1, 'entries' => $rawEntries]);
    }

    #[\Override]
    public static function folderOfEntry(array $raw, array $rawEntry): ?string
    {
        $newPath = Cast::toString($rawEntry['new_path'] ?? '');
        if (!PathNormalizer::isBlank($newPath)) {
            return dirname($newPath);
        }
        $destination = trim(Cast::toString($raw['destination_dir'] ?? ''));

        return $destination === '' ? null : $destination;
    }

    #[\Override]
    public function folderOf(PlanEntryInterface $entry): ?string
    {
        return $entry instanceof FileOpEntry ? dirname($this->newPathOf($entry)) : null;
    }

    /** The path this plan gives the file of `$entry`, before a name that is too long is fitted. */
    public function newPathOf(FileOpEntry $entry): string
    {
        return $entry->newPath ?? PathNormalizer::join($this->destinationDir, basename($entry->path));
    }

    /**
     * @param array<string, mixed> $raw
     * @return Result<self>
     */
    private static function build(array $raw, bool $withEntries): Result
    {
        $destinationDir = trim(Cast::toString($raw['destination_dir'] ?? ''));
        if ($destinationDir === '') {
            return Result::invalidArgumentFailure('Choose a destination folder.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $readsMovesAtStart = self::readsMovesAtStart($raw);
        $entries = [];
        if ($withEntries && !$readsMovesAtStart) {
            $entriesResult = PlanValidation::parseFileOpEntries($raw);
            if ($entriesResult->isFailure()) {
                return Result::invalidArgumentFailure($entriesResult->getMessage(), LogLevel::Notice);
            }
            $entries = $entriesResult->getValue();
        } elseif (!$withEntries) {
            $version = PlanValidation::requireVersion($raw);
            if ($version->isFailure()) {
                return Result::invalidArgumentFailure($version->getMessage(), LogLevel::Notice);
            }
        }

        $pruneRoots = [];
        if (isset($raw['prune_roots']) && is_array($raw['prune_roots'])) {
            foreach ($raw['prune_roots'] as $root) {
                $rootPath = Cast::toString($root);
                if (!PathNormalizer::isBlank($rootPath)) {
                    $pruneRoots[] = $rootPath;
                }
            }
        }

        $undoOf = max(0, Cast::toInt($raw['undo_of'] ?? 0));

        return Result::successWithObject(
            new self(
                $destinationDir,
                Cast::toBool($raw['ask_connections_to_rescan'] ?? false),
                Cast::toBool($raw['take_sidecars'] ?? true),
                $pruneRoots,
                $entries,
                $undoOf,
                $undoOf > 0
                    ? array_values(array_filter(array_map(static fn(mixed $folder): string => Cast::toString($folder), is_array($raw['made_folders'] ?? null) ? $raw['made_folders'] : []), static fn(string $folder): bool => !PathNormalizer::isBlank($folder)))
                    : null,
                $readsMovesAtStart,
            ),
            'Plan validated.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    #[\Override]
    public function destinationFolder(): string
    {
        return $this->destinationDir;
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(FileOpEntry $e): string => $e->path, $this->entries);
    }

    /** @return list<FileOpEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }
}
