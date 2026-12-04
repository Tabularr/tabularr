<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Parsing;

use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleLine;

class SubtitleLineFactory
{
    public function create(): SubtitleLine
    {
        $cleanerData = new SubtitleCleanerLineData();
        return new SubtitleLine($cleanerData);
    }
}
