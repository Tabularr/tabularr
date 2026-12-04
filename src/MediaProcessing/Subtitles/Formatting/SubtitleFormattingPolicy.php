<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Formatting;

use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\SubtitleFile;

interface SubtitleFormattingPolicy
{
    /** @return Result<mixed> */
    public function formatToTarget(SubtitleFile $subtitleFile): Result;

    /** @return Result<string> */
    public function getOutputFileName(string $inputFile): Result;
}
