<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * Plan for the Copy Files task: copy a set of files into one destination directory,
 * keeping each file's basename. It shares the envelope with {@see MovePlan} and is a
 * distinct type so the registry and the task can tell a copy from a move. A folder copy is
 * expanded into per-file entries whose `new_path` preserves the source subtree.
 * `take_sidecars`, on unless a plan turns it off, copies each video's sidecars with it.
 *
 * A run of Copy Files reads the entries a page at a time from the rows of `job_plan_entries`, see
 * {@see PlanReadInPagesInterface}, and the plan it holds has none, as a run of Move Files does.
 */
final readonly class CopyPlan implements PlanReadInPagesInterface, WritesIntoFolder
{
    /** @param list<FileOpEntry> $entries */
    private function __construct(
        public string $destinationDir,
        public bool   $askConnections,
        public bool   $takeSidecars,
        private array $entries,
    ) {}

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
        return MovePlan::folderOfEntry($raw, $rawEntry);
    }

    #[\Override]
    public function folderOf(PlanEntryInterface $entry): ?string
    {
        return $entry instanceof FileOpEntry ? dirname($this->newPathOf($entry)) : null;
    }

    /** The path this plan gives the copy of the file of `$entry`, before a name that is too long is fitted. */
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

        $entries = [];
        if ($withEntries) {
            $entriesResult = PlanValidation::parseFileOpEntries($raw);
            if ($entriesResult->isFailure()) {
                return Result::invalidArgumentFailure($entriesResult->getMessage(), LogLevel::Notice);
            }
            $entries = $entriesResult->getValue();
        } else {
            $version = PlanValidation::requireVersion($raw);
            if ($version->isFailure()) {
                return Result::invalidArgumentFailure($version->getMessage(), LogLevel::Notice);
            }
        }

        return Result::successWithObject(
            new self(
                $destinationDir,
                Cast::toBool($raw['ask_connections_to_rescan'] ?? false),
                Cast::toBool($raw['take_sidecars'] ?? true),
                $entries,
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
