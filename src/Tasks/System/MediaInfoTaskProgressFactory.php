<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Progress\WorkProgressListener;
use App\MediaInfo\Services\MediaInfoCheckProgressFactory;
use App\Tasks\Execution\Support\TaskProgressReporter;

/**
 * Builds the progress an in-process media info task hands its run: a line in the log once per
 * interval, and every count on the task's bar through {@see MediaInfoTaskProgress}.
 */
final class MediaInfoTaskProgressFactory
{
    public function __construct(private readonly MediaInfoCheckProgressFactory $checkProgress) {}

    public function create(TaskProgressReporter $reporter): WorkProgressListener
    {
        return $this->checkProgress->create(new MediaInfoTaskProgress($reporter));
    }
}
