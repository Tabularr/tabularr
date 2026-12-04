<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Plan for the Copy Files task: copy a set of files into one destination directory,
 * keeping each file's basename. It shares the envelope with {@see MovePlan} and is a
 * distinct type so the registry and the task can tell a copy from a move. A folder copy is
 * expanded into per-file entries whose `new_path` preserves the source subtree.
 * `take_sidecars`, on unless a plan turns it off, copies each video's sidecars with it.
 */
final readonly class CopyPlan implements PlanInterface, WritesIntoFolder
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
        $destinationDir = trim(Cast::toString($raw['destination_dir'] ?? ''));
        if ($destinationDir === '') {
            return Result::invalidArgumentFailure('Choose a destination folder.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $entriesResult = PlanValidation::parseFileOpEntries($raw);
        if ($entriesResult->isFailure()) {
            return Result::invalidArgumentFailure($entriesResult->getMessage(), LogLevel::Notice);
        }

        return Result::successWithObject(
            new self(
                $destinationDir,
                Cast::toBool($raw['ask_connections_to_rescan'] ?? false),
                Cast::toBool($raw['take_sidecars'] ?? true),
                $entriesResult->getValue(),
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
