<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Cleaning\CleanPreview;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleAdDetector;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexCleaner;
use App\MediaProcessing\Subtitles\Cues\CueFactory;
use App\MediaProcessing\Subtitles\Cues\CueListAdapter;
use App\MediaProcessing\Subtitles\Editing\SubtitleCueEditor;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Formatting\AssFormattingPolicy;
use App\MediaProcessing\Subtitles\Formatting\SrtFormattingPolicy;
use App\MediaProcessing\Subtitles\Formatting\SubtitleFormatter;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use Tests\Support\FileTransferFactory;
use Tests\Support\RunOptionsFactory;

/**
 * The real cleaner and its clean preview over one parser, as the container builds them, so
 * a test compares what the preview shows with what a clean writes.
 *
 * `$config` answers `getAppDir()` with the repository root, where the regex profile lives.
 */
final class SubtitleCleanerFactory
{
    /** @return array{CleanPreview, SubtitleCleaner} */
    public static function pipeline(Config $config, DisplayUtils $displayUtils, ?RunOptions $runOptions = null): array
    {
        $logger = FileTransferFactory::silentLogger();
        $handler = new ResultHandler($logger);
        $strings = new StringUtils($logger);
        $normalizer = new SubtitleTextNormalizer($logger);
        $reader = new SubtitleFileReader($logger, $normalizer);
        $lineFactory = new SubtitleLineFactory();
        $srt = new SrtParsingRule($logger, $lineFactory, $strings);
        $parser = new SubtitleParser(
            $handler,
            $reader,
            $srt,
            new AssParsingRule($lineFactory, $strings),
            new VttParsingRule($srt, $handler),
        );
        $cleaner = new SubtitleCleaner(
            $config,
            $runOptions ?? RunOptionsFactory::with(['formatting' => false]),
            $logger,
            $handler,
            $parser,
            new SubtitleFormatter($handler, new SrtFormattingPolicy($logger, $strings), new AssFormattingPolicy($strings)),
            new SubtitleRegexCleaner(),
            new SubtitleAdDetector(),
            $displayUtils,
            $reader,
            new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())),
            new CueTextCorrector($logger),
            FileTransferFactory::sameDevice(),
        );
        $preview = new CleanPreview(
            $parser,
            $normalizer,
            $cleaner,
            new CueListAdapter(new CueFactory(new CueAnalyzer())),
            $handler,
            new TaskRunFileFactory(),
        );

        return [$preview, $cleaner];
    }

    /** The cue editor of the Edit step over the real parser and writers. */
    public static function cueEditor(): SubtitleCueEditor
    {
        $logger = FileTransferFactory::silentLogger();
        $handler = new ResultHandler($logger);
        $strings = new StringUtils($logger);
        $normalizer = new SubtitleTextNormalizer($logger);
        $lineFactory = new SubtitleLineFactory();
        $srt = new SrtParsingRule($logger, $lineFactory, $strings);

        return new SubtitleCueEditor(
            new SubtitleParser($handler, new SubtitleFileReader($logger, $normalizer), $srt, new AssParsingRule($lineFactory, $strings), new VttParsingRule($srt, $handler)),
            $normalizer,
            new SubtitleFormatter($handler, new SrtFormattingPolicy($logger, $strings), new AssFormattingPolicy($strings)),
            new TaskRunFileFactory(),
            $handler,
        );
    }
}
