<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Factories;

use App\MediaProcessing\Audio\Models\AudioFile;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;

class TaskRunFileFactory
{
    public function createTaskRunFile(string $realPath): TaskRunFile
    {
        return new TaskRunFile($realPath);
    }

    public function createSubtitleFile(string $realPath): SubtitleFile
    {
        return new SubtitleFile($realPath, new SubtitleCleanerFileData());
    }

    public function createAudioFile(string $realPath): AudioFile
    {
        return new AudioFile($realPath);
    }
}
