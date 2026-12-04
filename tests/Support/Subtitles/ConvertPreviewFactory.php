<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Conversion\AssToSrtPolicy;
use App\MediaProcessing\Subtitles\Conversion\ConvertPreview;
use App\MediaProcessing\Subtitles\Conversion\SrtToAssFormatter;
use App\MediaProcessing\Subtitles\Conversion\VttToSrtPolicy;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueListAdapter;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use Tests\Support\FileTransferFactory;

/** The convert preview Convert Subtitle Files runs, built from the real parser and policies. */
final class ConvertPreviewFactory
{
    public static function real(): ConvertPreview
    {
        $logger = FileTransferFactory::silentLogger();
        $handler = new ResultHandler($logger);
        $strings = new StringUtils($logger);
        $normalizer = new SubtitleTextNormalizer($logger);
        $lineFactory = new SubtitleLineFactory();
        $srt = new SrtParsingRule($logger, $lineFactory, $strings);
        $parser = new SubtitleParser($handler, new SubtitleFileReader($logger, $normalizer), $srt, new AssParsingRule($lineFactory, $strings), new VttParsingRule($srt, $handler));

        return new ConvertPreview(
            $parser,
            $normalizer,
            new AssToSrtPolicy(),
            new VttToSrtPolicy(),
            new SrtFormattingPolicy($logger, $strings),
            new SrtToAssFormatter(),
            new CueListAdapter(new CueFactory(new CueAnalyzer())),
            new TaskRunFileFactory(),
            $handler,
            new CueTextCorrector($logger),
        );
    }
}
