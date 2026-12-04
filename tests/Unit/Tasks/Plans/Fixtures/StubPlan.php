<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans\Fixtures;

use App\Core\Models\Result;
use App\Core\Models\LogLevel;
use App\Tasks\Plans\PlanEntry;
use App\Tasks\Plans\PlanInterface;
use App\Tasks\Plans\PlanValidation;

/**
 * Minimal concrete plan DTO used to exercise the plan infrastructure (TaskHandler
 * launch validation, BatchTaskAdapter hydration). Validates exactly like a base plan: version 1 + non-empty entries with a
 * positive media_file_id and non-empty path.
 */
final class StubPlan implements PlanInterface
{
    /** @param list<PlanEntry> $entries */
    private function __construct(private readonly array $entries)
    {
    }

    #[\Override]
    public static function fromArray(array $raw): Result
    {
        $versionResult = PlanValidation::requireVersion($raw);
        if ($versionResult->isFailure()) {
            return $versionResult;
        }

        $entriesResult = PlanValidation::requireEntries($raw);
        if ($entriesResult->isFailure()) {
            return $entriesResult;
        }

        $entries = [];
        foreach ($entriesResult->getValue() as $rawEntry) {
            $entryResult = PlanValidation::parseBaseEntry($rawEntry);
            if ($entryResult->isFailure()) {
                return $entryResult;
            }
            $entries[] = $entryResult->getValue();
        }

        return Result::successWithObject(new self($entries), 'Plan validated.', LogLevel::Debug)->withCategory('StubPlan');
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(PlanEntry $e): string => $e->path, $this->entries);
    }

    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }
}
