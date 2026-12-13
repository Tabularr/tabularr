<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor whose row is a written file that stands for a folder names what the row stands for,
 * so the task monitor shows that in place of the file's name, as Write NFO Files names the series on
 * the row of its `tvshow.nfo` and the album on the row of its `album.nfo`.
 *
 * A task that works once for each season or title declares its report unit on `#[Task]` instead,
 * and the runner names the unit's row. {@see \App\Tasks\Batch\Processors\BatchItemProcessor} asks
 * this as it saves each row's report.
 */
interface NamesRowSubjectInterface
{
    /** What the row of `$path` stands for, such as the series folder's name, or '' for the file itself. */
    public function rowSubject(string $path): string;
}
