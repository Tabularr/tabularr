<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;

/**
 * Decides the language whose repairs of what OCR misreads one subtitle gets, from
 * {@see OcrMisreadings}, along with the other repairs of a language, such as English's repair of a
 * possessive split from its name.
 *
 * The language is the one the subtitle's text reads reliably as, read with the detector and the
 * certainty the New Subtitles page reads it with, through
 * {@see \App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection::isReliable()}, so the
 * page's Text errors alert and the Fix tasks treat one subtitle alike. Where the text cannot say,
 * because it is too short, mixed, or close to another language, the language the subtitle's name
 * claims decides, and a subtitle whose name claims none gets no language, so no repair of one
 * language reaches text of another: French writes l', and Italian and Polish a lone i, which the
 * English repairs would change. A text of a few words names a language by chance, as "Wait, l'm
 * coming." reads as Catalan, which is why only a reliable reading outranks the name.
 */
final readonly class RepairLanguageRule
{
    /**
     * @param string|null $byName the ISO 639-2 code of the language the subtitle's name claims, such as eng, or null when it claims none
     */
    public function __construct(
        private ?string $byName,
        private TextLanguageDetector $detector,
        private LanguageUtils $languages,
    ) {}

    /**
     * The ISO 639-2 code of the language the subtitle gets the repairs of, such as eng or fra, or
     * null when neither its text nor its name tells one.
     *
     * @param string $cueText the text of the subtitle's cues, one cue per line
     */
    public function languageOf(string $cueText): ?string
    {
        $detection = $this->detector->detect($cueText);
        if ($detection->isReliable()) {
            return $this->languages->iso639Code($detection->language);
        }

        return $this->byName;
    }
}
