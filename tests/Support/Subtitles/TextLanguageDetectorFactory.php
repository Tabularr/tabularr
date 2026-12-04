<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;

/** The language detector as the app builds it, with its shipped vocabulary, for a test that reads real text. */
final class TextLanguageDetectorFactory
{
    public static function real(): TextLanguageDetector
    {
        return new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary());
    }
}
