<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Results\ProcessOutcome;

/**
 * A processor that produces its own file list instead of having one discovered.
 *
 * {@see \App\Tasks\Batch\Processors\BatchFileDiscoverer} asks it rather than walking the
 * disk or querying the library. It exists for a task whose files do not exist when the run
 * starts: an upload's files arrive while the run waits for them, from a staging directory
 * the walk is built never to see. It also keeps a plan's own order and its missing files,
 * which a walk sorts and drops. The returned paths are spelled the way the library spells
 * them, and they go through the rest of the run like discovered ones. The run skips a path
 * that is not a file on disk as not found.
 */
interface ProvidesOwnFilesInterface
{
    /**
     * The files this run processes, in the order it processes them.
     *
     * `$claim` is the run's per-file mutation claim, and null on a run with no job. A
     * processor that overwrites an existing file while it provides takes the claim on that
     * file first, because the per-item loop that claims for every other task has not
     * started yet.
     *
     * @return list<string>
     */
    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array;

    /**
     * The outcome of a provided path the processor settled while it provided the files,
     * such as an upload it could not place, or null for a path the run processes.
     *
     * The run records a settled path's row with this outcome and never calls processItem()
     * for it. The row has no library identity, so a path that names no file on disk is never
     * registered. The run asks once for each provided path, in the order provided.
     */
    public function settledOutcome(string $path): ?ProcessOutcome;
}
