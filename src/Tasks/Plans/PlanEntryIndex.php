<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * The entries of the plan a run works through, as the run asks for them: the entry of one path, the
 * entries in or below a folder, the entries that go into a folder, and every entry a page at a time in
 * the order of their path. {@see PlanEntriesInMemory} answers from a plan held whole, and
 * {@see \App\Tasks\Jobs\PlanEntriesInRows} from the rows of `job_plan_entries`, so a task that asks
 * only this holds a page of a plan of any size.
 *
 * Paths are compared as {@see \App\Core\Utils\PathNormalizer::onDiskKey()} compares them.
 */
interface PlanEntryIndex
{
    /**
     * The entries at `$path`, in plan order, or none.
     *
     * @return list<PlanEntryInterface>
     */
    public function at(string $path): array;

    /**
     * Every entry, a page at a time in the order of their path.
     *
     * @return \Generator<int, list<PlanEntryInterface>>
     */
    public function pages(): \Generator;

    /**
     * The entries whose path is `$folder` or lies below it, a page at a time in the order of their path.
     *
     * @return \Generator<int, list<PlanEntryInterface>>
     */
    public function pagesBelow(string $folder): \Generator;

    /**
     * The paths of the entries whose file is directly in `$folder`, in the order of their path.
     *
     * @return list<string>
     */
    public function pathsIn(string $folder): array;

    /**
     * The entries whose file goes into `$folder`, in plan order.
     *
     * @return list<PlanEntryInterface>
     */
    public function into(string $folder): array;

    /**
     * Those of `$paths` that are the path of an entry.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function planned(array $paths): array;

    /** Whether a read of the entries failed, after which the index answers as if they were not there. */
    public function failed(): bool;
}
