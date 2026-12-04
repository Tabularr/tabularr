<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueListAdapter;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use Tests\Support\FileTransferFactory;

/**
 * A {@see CueListLoader} over the real parser, so a cue test reads text the way the cleaner
 * does rather than the way a double says it would.
 */
final class CueListLoaderFactory
{
    public static function real(): CueListLoader
    {
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $stringUtils = new StringUtils($logger);
        $lineFactory = new SubtitleLineFactory();
        $normalizer = new SubtitleTextNormalizer($logger);
        $srt = new SrtParsingRule($logger, $lineFactory, $stringUtils);

        return new CueListLoader(
            new SubtitleParser(
                $resultHandler,
                new SubtitleFileReader($logger, $normalizer),
                $srt,
                new AssParsingRule($lineFactory, $stringUtils),
                new VttParsingRule($srt, $resultHandler),
            ),
            $normalizer,
            new CueListAdapter(new CueFactory(new CueAnalyzer())),
            new TaskRunFileFactory(),
            $resultHandler,
        );
    }
}
