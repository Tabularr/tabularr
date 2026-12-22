<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Models\Result;

/**
 * A plan whose run reads its entries a page at a time from the rows of `job_plan_entries` rather than
 * holding them whole, see {@see PlanEntryIndex}. The run holds the plan without its entries, and reads
 * each entry it needs through the index the registry gives it, so a move of 200,000 files holds a page.
 */
interface PlanReadInPagesInterface extends PlanInterface
{
    /**
     * The plan without its entries, from a raw plan whose entries are rows.
     *
     * @param array<string, mixed> $raw
     * @return Result<static>
     */
    public static function withoutEntriesFromArray(array $raw): Result;

    /**
     * The typed entries of raw entries of this plan, in their order.
     *
     * @param list<array<string, mixed>> $rawEntries
     * @return Result<list<PlanEntryInterface>>
     */
    public static function entriesFromArray(array $rawEntries): Result;

    /**
     * The folder the file of a raw entry goes into, read with the rest of the raw plan, or null for an
     * entry that goes to no folder.
     *
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $rawEntry
     */
    public static function folderOfEntry(array $raw, array $rawEntry): ?string;

    /** The folder the file of an entry goes into, or null for an entry that goes to no folder. */
    public function folderOf(PlanEntryInterface $entry): ?string;
}
