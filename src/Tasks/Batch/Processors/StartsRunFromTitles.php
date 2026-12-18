<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Tasks\Batch\Models\ListedRunTitles;

/**
 * Writes {@see \App\Tasks\Batch\Contracts\RunStartProcessorInterface::beforeRun()} as
 * beforeRunOfTitles() over the list grouped by {@see runStartTitleOf()}, so a run that holds its
 * whole list and a run that works a page of titles at a time start a processor the same way. A
 * processor that reads no title of the run keeps the default, which puts every file in one.
 */
trait StartsRunFromTitles
{
    /**
     * @param list<string> $files
     * @param (\Closure(string): void)|null $report
     */
    public function beforeRun(array $files, ?\Closure $report = null): void
    {
        $this->beforeRunOfTitles(ListedRunTitles::of($files, $this->runStartTitleOf(...)), $report);
    }

    /** The title folder the run's start reads a file under. */
    protected function runStartTitleOf(string $file): string
    {
        return '';
    }
}
