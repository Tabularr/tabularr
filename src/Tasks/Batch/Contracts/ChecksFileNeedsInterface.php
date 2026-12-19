<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Tasks\Batch\Models\MissingNeed;

/**
 * A processor that knows which of its files need a model or a tool that cannot run here, such as a
 * picture subtitle track whose language's model is not installed, from what the library stores of
 * each file, without opening it.
 *
 * A run asks it before its first file. A run whose every file needs a missing model or tool stops
 * there with one sentence that names it and where to install it, rather than opening each file to
 * skip it, and a run where some files need it works on the rest. The engine judges the tools a task
 * declares in `toolsFor` for an MKV and for any other file by itself, so a processor answers for
 * what only it can tell.
 */
interface ChecksFileNeedsInterface
{
    /**
     * The models and tools a file of the run may need that cannot run now, asked once a run. An
     * empty list means the run checks no file.
     *
     * @return list<MissingNeed>
     */
    public function missingNeeds(): array;

    /**
     * Of `$paths`, each one that cannot be worked on without one of `$missing`, with the key of the
     * need. A path the processor can work on, or knows nothing of, is left out.
     *
     * @param list<string> $paths
     * @param list<MissingNeed> $missing
     * @return array<string, string>
     */
    public function filesWaitingFor(array $paths, array $missing): array;
}
