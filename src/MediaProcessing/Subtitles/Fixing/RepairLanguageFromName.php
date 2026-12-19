<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\SubtitleLanguageFromName;

/**
 * Reads the language a subtitle's file name claims, which decides the repairs of what OCR misreads
 * where the subtitle's text is too short or too mixed to tell its language, through
 * {@see RepairLanguageRule}. Fix Subtitles reads a subtitle's name with it, and the New Subtitles
 * page reads a row's file name with it, so the page's Text errors alert counts the repairs Fix
 * makes.
 */
final readonly class RepairLanguageFromName
{
    /**
     * The tags a name gives English subtitles with: English, and `enm`, Middle English, which some
     * release writers tag English subtitles with and which has no two-letter code.
     */
    private const array ENGLISH_TAGS = ['en', 'enm'];

    public function __construct(
        private SubtitleLanguageFromName $language,
        private LanguageUtils $languages,
    ) {}

    /**
     * The ISO 639-2 code of the language a subtitle's file name claims, such as eng for `.en.srt`
     * and `.enm.srt`, or null when it claims none or one no code is known for.
     */
    public function languageOf(string $baseName): ?string
    {
        if ($this->language->matchesLanguages($baseName, self::ENGLISH_TAGS)) {
            return 'eng';
        }

        return $this->languages->iso639Code($this->language->resolve($baseName));
    }
}
