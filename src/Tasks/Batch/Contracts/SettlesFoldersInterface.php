<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor that answers for a whole folder at once instead of for each file in it.
 *
 * {@see \App\Tasks\Execution\BatchTaskAdapter} asks it before discovery, so a run over a
 * library path costs a few requests rather than a walk of every file. A run whose folders are
 * all settled, and which names no file, ends there with {@see closingSentence()}.
 */
interface SettlesFoldersInterface
{
    /**
     * Settles the folders this processor answers for whole, and returns the ones the run
     * still processes file by file.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    public function settleFolders(array $folders): array;

    /** Whether part of what {@see settleFolders()} took on could not be done. */
    public function leftFoldersUnsettled(): bool;

    /** The run's outcome in a sentence, or null when the counts say it. */
    public function closingSentence(): ?string;
}
