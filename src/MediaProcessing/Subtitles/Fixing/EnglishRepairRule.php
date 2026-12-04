<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;

/**
 * Decides whether one subtitle gets the fixer's repairs of letters that a scan of English text
 * misread, such as a lone lowercase i read for I, or l'm read for I'm.
 *
 * A subtitle whose name claims English gets them, and one whose name claims another language does
 * not, because French writes l' and Italian a lone i. A subtitle whose name claims no language gets
 * them only when its text reads as English or is too short to name a language, so a Polish or an
 * Italian subtitle named `Movie.srt` keeps every "i" that is a word. The text is read with the
 * detector the New Subtitles page reads it with, through
 * {@see \App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection::nameableLanguage()}, so
 * the page's Text errors alert and the Fix tasks treat one subtitle alike.
 */
final readonly class EnglishRepairRule
{
    /** The language code the detector gives English text. */
    private const string ENGLISH = 'EN';

    /**
     * @param bool|null $byName true when the subtitle's name claims English, false when it claims
     *                          another language, and null when it claims none, so the text decides
     */
    public function __construct(
        private ?bool $byName,
        private TextLanguageDetector $detector,
    ) {}

    /**
     * Whether the repairs run on this subtitle.
     *
     * @param string $cueText the text of the subtitle's cues, one cue per line, which is read only when the name claims no language
     */
    public function appliesTo(string $cueText): bool
    {
        if ($this->byName !== null) {
            return $this->byName;
        }
        $language = $this->detector->detect($cueText)->nameableLanguage();

        return $language === null || strtoupper($language) === self::ENGLISH;
    }
}
