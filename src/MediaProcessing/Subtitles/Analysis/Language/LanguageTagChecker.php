<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;

/**
 * Compares a subtitle's language tag with the language `TextLanguageDetector` reads in its text.
 *
 * A tag is any form a track or a file name carries, such as `eng`, `en`, `pt-BR` or `und`.
 * Only a reliable detection can flag a subtitle. A tag the detector cannot read is never
 * compared, because no detection could agree with it.
 */
final readonly class LanguageTagChecker
{
    /** The tag a Matroska track carries when it names no language. */
    public const string UNDETERMINED_TAG = 'und';

    public function __construct(
        private TextLanguageDetector $detector,
        private LanguageUtils $languageUtils,
    ) {}

    /**
     * The text of a subtitle's cues as the check reads it, one cue per line. The task that checks
     * subtitle languages and the New Subtitles page both read a subtitle through it, so the two
     * never judge the same subtitle differently.
     */
    public static function cueText(CueList $cues): string
    {
        return implode("\n", array_map(static fn(Cue $cue): string => $cue->text, $cues->cues));
    }

    /** Whether a tag names no language: blank or `und`. */
    public static function isUntagged(string $tag): bool
    {
        $tag = strtolower(trim($tag));

        return $tag === '' || $tag === self::UNDETERMINED_TAG;
    }

    /** The verdict for subtitle text, one line of dialogue per line, against its tag. */
    public function check(string $text, string $tag): LanguageTagCheck
    {
        if (self::isUntagged($tag)) {
            $detection = $this->detector->detect($text);
            $verdict = $detection->isReliable() ? LanguageTagVerdict::Untagged : LanguageTagVerdict::Undetermined;

            return new LanguageTagCheck($verdict, $tag, $detection);
        }

        $iso2 = $this->languageUtils->normalizeToIso2($tag);
        if ($iso2 === null || !$this->detector->canRead($iso2)) {
            return new LanguageTagCheck(LanguageTagVerdict::Unchecked, $tag);
        }

        return $this->checkDetection($this->detector->detect($text), $tag);
    }

    /** Applies the same tag policy to a detection retained after extracted text eviction. */
    public function checkDetection(LanguageDetection $detection, string $tag): LanguageTagCheck
    {
        if (self::isUntagged($tag)) {
            return new LanguageTagCheck($detection->isReliable() ? LanguageTagVerdict::Untagged : LanguageTagVerdict::Undetermined, $tag, $detection);
        }
        $iso2 = $this->languageUtils->normalizeToIso2($tag);
        if ($iso2 === null || !$this->detector->canRead($iso2)) {
            return new LanguageTagCheck(LanguageTagVerdict::Unchecked, $tag);
        }
        $verdict = match (true) {
            !$detection->isReliable() => LanguageTagVerdict::Undetermined,
            $detection->agreesWith($iso2) => LanguageTagVerdict::Matches,
            default => LanguageTagVerdict::Mislabeled,
        };

        return new LanguageTagCheck($verdict, $tag, $detection);
    }
}
