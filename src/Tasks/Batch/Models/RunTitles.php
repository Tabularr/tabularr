<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

/**
 * The title folders of a run, which a task that looks at the whole run before its first file reads
 * one at a time, so it holds a title's files rather than the run's.
 *
 * A run that holds its whole list gives them from the list ({@see ListedRunTitles}), and a run that
 * works a page of titles at a time from its working table
 * ({@see \App\Tasks\Batch\Processors\RunList}), each title once, in the order of its first file
 * in the run, the files outside every library under the title folder ''.
 */
interface RunTitles
{
    /**
     * Each title folder of the run with its first file and its count of files.
     *
     * @return iterable<int, RunTitle>
     */
    public function titles(): iterable;

    /**
     * The run's files of these title folders, in the run's order.
     *
     * @param list<string> $titlePaths
     * @return list<string>
     */
    public function filesOf(array $titlePaths): array;
}
