<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Plan for the Accept Staged Output task: the staged outputs of one run to install.
 *
 * ```jsonc
 * { "version": 1, "staging_job_id": 27102,
 *   "entries": [ { "media_file_id": 123, "path": "D:/TV/Show/Show S01E01-E02.mkv", "staged_id": 7 } ] }
 * ```
 *
 * Each entry targets the original, which is the file still in the library. The staged row
 * says where its outputs wait and where they go.
 */
final readonly class AcceptStagedOutputPlan implements PlanInterface
{
    /** @param list<AcceptStagedOutputEntry> $entries */
    private function __construct(
        public int    $stagingJobId,
        private array $entries,
    ) {}

    #[\Override]
    public static function fromArray(array $raw): Result
    {
        $versionResult = PlanValidation::requireVersion($raw);
        if ($versionResult->isFailure()) {
            return Result::invalidArgumentFailure($versionResult->getMessage(), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $rawEntriesResult = PlanValidation::requireEntries($raw);
        if ($rawEntriesResult->isFailure()) {
            return Result::invalidArgumentFailure($rawEntriesResult->getMessage(), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $entries = [];
        foreach ($rawEntriesResult->getValue() as $rawEntry) {
            $baseResult = PlanValidation::parseBaseEntry($rawEntry);
            if ($baseResult->isFailure()) {
                return Result::invalidArgumentFailure($baseResult->getMessage(), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $stagedId = Cast::toInt($rawEntry['staged_id'] ?? 0);
            if ($stagedId <= 0) {
                return Result::invalidArgumentFailure('Plan entry has an invalid staged_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $base = $baseResult->getValue();
            $entries[] = new AcceptStagedOutputEntry($base->mediaFileId, $base->path, $stagedId);
        }

        return Result::successWithObject(
            new self(Cast::toInt($raw['staging_job_id'] ?? 0), $entries),
            'Plan validated.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(AcceptStagedOutputEntry $entry): string => $entry->path, $this->entries);
    }

    /** @return list<AcceptStagedOutputEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }
}
