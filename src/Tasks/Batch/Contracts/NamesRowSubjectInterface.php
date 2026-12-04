<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor whose row can stand for more than its file names what the row stands for, so the
 * task monitor shows that in place of the file's name.
 *
 * A task that takes one file for each title, such as the Plex lock task, gives a row for each
 * series, and the row names the series rather than the first episode it was given. A task that
 * writes a file for a whole series, such as `tvshow.nfo`, names the series on that file's row.
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor} asks it as it saves each row's report.
 */
interface NamesRowSubjectInterface
{
    /** What the row of `$path` stands for, such as the series folder's name, or '' for the file itself. */
    public function rowSubject(string $path): string;
}
