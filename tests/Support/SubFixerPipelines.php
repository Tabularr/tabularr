<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipelineFactory;
use Tests\Support\Subtitles\TextLanguageDetectorFactory;

/** One place for a {@see SubFixerPipelineFactory} wired for a test. */
final class SubFixerPipelines
{
    public static function factory(): SubFixerPipelineFactory
    {
        return new SubFixerPipelineFactory(
            new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())),
            TextLanguageDetectorFactory::real(),
            new LanguageUtils(),
        );
    }
}
