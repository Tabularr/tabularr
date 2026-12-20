<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Library\Rename\StoppedRename;
use App\Tasks\Batch\Results\MediaMutationFact;

/**
 * What one pass over the renames that stopped runs left has done so far: what the connections and an
 * open Media Table are told once the pass is over, what each rename came to, and the files that are no
 * files of the run that makes the pass.
 *
 * A row stays written down until {@see $ends} is called after the connections were told, so a pass that
 * is stopped itself leaves the next one to tell them.
 */
final class StoppedRenamePass
{
    /** @var list<array{kind: string, oldPath: string, newPath: string}> The changes of runs that ask connections to rescan. */
    public array $changes = [];

    /** @var list<MediaMutationFact> */
    public array $facts = [];

    /** @var list<StoppedRename> */
    public array $renames = [];

    /** @var list<string> */
    public array $leftOut = [];

    /** @var list<\Closure(): void> What ends each finished row. */
    public array $ends = [];

    /**
     * @param int $now The Unix time now.
     * @param bool $dueOnly Whether a row whose next attempt is not due yet is left alone.
     */
    public function __construct(
        public readonly int $now,
        public readonly bool $dueOnly = false,
    ) {}

    /** @param list<string> $paths */
    public function leaveOut(array $paths): void
    {
        $this->leftOut = array_values(array_unique([...$this->leftOut, ...$paths]));
    }
}
