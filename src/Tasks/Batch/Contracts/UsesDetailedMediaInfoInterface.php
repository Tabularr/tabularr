<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * A processor that acts on a file by a stored MediaInfo field a fast read can get wrong.
 *
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor} asks it for each file before the file
 * joins a batch, and {@see \App\Tasks\Batch\DetailedMediaInfoCheck} holds the file back, or
 * reads its Detailed MediaInfo first, when the file's stored row comes from a fast read that
 * can hide a value of one of the fields. A processor names only the fields the run in hand
 * uses, so a template without an audio format token never makes a file wait.
 * docs/MEDIAINFO_PARSE_SPEED.md "Tasks that need Detailed MediaInfo" lists every processor.
 */
interface UsesDetailedMediaInfoInterface
{
    /** The fields this run acts on `$taskRunFile` by, read after the run's options are in place. */
    public function detailedMediaInfoNeed(TaskRunFile $taskRunFile): DetailedMediaInfoNeed;

    /**
     * The tooltip of the Detailed MediaInfo label beside the task's name in Run Task, which says
     * when the task waits for a file's Detailed MediaInfo and why, in whole sentences.
     */
    public static function detailedMediaInfoLabelTitle(): string;
}
