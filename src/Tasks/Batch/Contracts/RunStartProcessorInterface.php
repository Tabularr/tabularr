<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Tasks\Batch\Models\RunTitles;

/**
 * Optional lifecycle hook for a processor that looks at the whole run before its first batch. It
 * settles no file, and one that cannot go on says so in its batches.
 *
 * A run that works a page of titles at a time asks {@see beforeRunOfTitles()} with the titles of
 * its working table, so the processor reads one title's files at a time. A run that holds its whole
 * list asks {@see beforeRun()} with the list, which
 * {@see \App\Tasks\Batch\Processors\StartsRunFromTitles} hands to beforeRunOfTitles() grouped by
 * title folder, so both runs start the same way.
 */
interface RunStartProcessorInterface
{
    /**
     * @param list<string> $files The files the run found, in its order.
     * @param (\Closure(string): void)|null $report Shows a line as what the run does now, for work
     *        that takes long enough for a person to wonder whether the run still moves.
     */
    public function beforeRun(array $files, ?\Closure $report = null): void;

    /**
     * The same, given the run's title folders, which the processor reads one at a time.
     *
     * @param (\Closure(string): void)|null $report As for {@see beforeRun()}.
     */
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void;
}
