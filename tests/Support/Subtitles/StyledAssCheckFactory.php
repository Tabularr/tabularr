<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\Analysis\AssSubtitleAnalyzer;
use App\MediaProcessing\Subtitles\Analysis\StyledAssCheck;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use Tests\Support\FileTransferFactory;

/**
 * The styled ASS check over a real embedded text cache in the given directory, with the real
 * parser and analyzer. The check only reads finished extractions, so none is started.
 */
final class StyledAssCheckFactory
{
    public static function over(string $cacheDirectory, ?LoggerInterface $logger = null): StyledAssCheck
    {
        $logger ??= FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $strings = new StringUtils($logger);

        return new StyledAssCheck(
            new EmbeddedTextCache(new EmbeddedTextStore($cacheDirectory), new EmbeddedTextExtractionLauncher($logger, new \App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionQueue(new EmbeddedTextStore($cacheDirectory))), $resultHandler, $logger),
            new SubtitleHelper(new RunOptions([]), $logger, $strings),
            new AssSubtitleAnalyzer($logger, $strings),
            $resultHandler,
            $logger,
        );
    }

    /** A check whose cache holds nothing, so every embedded ASS track reads as not yet known. */
    public static function empty(): StyledAssCheck
    {
        return self::over(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'styled-ass-check-empty-' . getmypid());
    }
}
