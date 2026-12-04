<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Parsing;

use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\SubtitleFile;

interface SubtitleParsingRule
{
    /** @return Result<mixed> */
    public function parseFile(SubtitleFile $subtitleFile): Result;
}
