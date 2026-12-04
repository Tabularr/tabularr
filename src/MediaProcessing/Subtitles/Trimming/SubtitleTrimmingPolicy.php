<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Trimming;

use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\SubtitleFile;

interface SubtitleTrimmingPolicy
{
    /** @return Result<mixed> */
    public function trimToDuration(SubtitleFile $subtitleFile, float $trimSeconds): Result;

}
