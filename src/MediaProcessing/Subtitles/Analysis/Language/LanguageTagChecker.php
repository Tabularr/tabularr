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

    /**
     * How many cues read as a language other than `$language`, the language the whole text reads
     * as, and how many cues name a language at all, so a task can tell a track of one language
     * with a few lines of another from a track that holds two. A cue names a language when the
     * detector finds any word of a language it knows in it, however short the cue, and it reads as
     * another language when that language leads it and `$language`, if it scores at all, scores
     * under half as much, so a word two languages share, such as no, counts for neither.
     *
     * @param list<string> $cues Each cue's text.
     * @return array{0: int, 1: int} The cues in another language, and the cues that name one.
     */
    public function cuesInAnotherLanguage(array $cues, string $language): array
    {
        $other = 0;
        $named = 0;
        foreach ($cues as $cue) {
            $detection = $this->detector->detect($cue);
            if ($detection->language === null) {
                continue;
            }
            $named++;
            if ($detection->agreesWith($language)) {
                continue;
            }
            $trailsByHalf = $detection->runnerUp === null || !in_array($detection->runnerUp, LanguageDetection::agreeingLanguages($language), true) || $detection->runnerUpRatio < 0.5;
            if ($trailsByHalf) {
                $other++;
            }
        }

        return [$other, $named];
    }

    /** Whether a tag names no language: blank or `und`. */
    public static function isUntagged(string $tag): bool
    {
        $tag = strtolower(trim($tag));

        return $tag === '' || $tag === self::UNDETERMINED_TAG;
    }

    /**
     * The verdict for a subtitle's cues against its tag. A subtitle with no visible text is
     * blank, which the detection is not run on, because nothing in it can disagree with a tag.
     */
    public function checkCues(CueList $cues, string $tag): LanguageTagCheck
    {
        if ($cues->isBlank()) {
            return $this->checkDetection(LanguageDetection::blank(), $tag);
        }

        return $this->check(self::cueText($cues), $tag);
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
        if ($detection->evidence === LanguageEvidence::Blank) {
            return new LanguageTagCheck(LanguageTagVerdict::Blank, $tag, $detection);
        }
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
