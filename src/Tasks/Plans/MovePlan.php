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
 */
final readonly class MovePlan implements PlanInterface, WritesIntoFolder
{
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

        $pruneRoots = [];
        if (isset($raw['prune_roots']) && is_array($raw['prune_roots'])) {
            foreach ($raw['prune_roots'] as $root) {
                $rootPath = Cast::toString($root);
                if (!PathNormalizer::isBlank($rootPath)) {
                    $pruneRoots[] = $rootPath;
                }
            }
        }

        return Result::successWithObject(
            new self(
                $destinationDir,
                Cast::toBool($raw['ask_connections_to_rescan'] ?? false),
                Cast::toBool($raw['take_sidecars'] ?? true),
                $pruneRoots,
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
