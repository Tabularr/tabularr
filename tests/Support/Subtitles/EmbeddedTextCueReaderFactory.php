<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCueReader;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;

/**
 * Builds a real {@see EmbeddedTextCueReader} over the real cue loader, so a test reads cues
 * the way the endpoint does rather than through a double.
 */
final class EmbeddedTextCueReaderFactory
{
    public static function real(): EmbeddedTextCueReader
    {
        return new EmbeddedTextCueReader(CueListLoaderFactory::real(), new CueFactory(new CueAnalyzer()));
    }
}
