<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use App\MediaProcessing\Subtitles\Facts\SubtitleTextLanguage;

/**
 * Language checks for the facts of a New Subtitles row in a test. A read of a subtitle's text
 * always checks its language, and a row whose language check did not run or could not decide
 * shows no green check, so a test about another fact gives its row a language that matches.
 */
final class SubtitleTextLanguages
{
    /** An English subtitle whose text reads as English. */
    public static function english(): SubtitleTextLanguage
    {
        return new SubtitleTextLanguage(LanguageTagVerdict::Matches, 'English', 'English', 'en');
    }
}
