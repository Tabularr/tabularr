<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\SubtitleFile;

interface SubtitleConversionPolicy
{
    /** @return Result<mixed> */
    public function convertTextLines(SubtitleFile $subtitleFile): Result;

}
