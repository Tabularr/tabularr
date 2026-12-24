<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * The language a text most likely reads as, how sure that is, and the runner-up.
 *
 * Languages are uppercase ISO2 codes, the form `LanguageUtils::normalizeToIso2()` and the
 * `language_normalized` columns use. A caller that acts on the answer, such as flagging a track
 * whose tag disagrees, acts only when `isReliable()` holds.
 */
final readonly class LanguageDetection
{
    /** The confidence from which a detection is reliable enough to act on. */
    public const float RELIABLE_CONFIDENCE = 0.8;

    /**
     * Tags the detector answers with another code, and the codes that agree with each.
     *
     * Norwegian is written as Bokmål or Nynorsk. A short text in Bosnian reads as Croatian or
     * Serbian, and Serbian that is written with `ije` reads as Bosnian. `SH` is the retired tag of
     * all three, and `MO`, `IW`, and `IN` are retired codes for Romanian, Hebrew, and Indonesian.
     *
     * @var array<string, list<string>>
     */
    private const array SAME_LANGUAGE = [
        'NO' => ['NB', 'NN'],
        'BS' => ['BS', 'HR', 'SR'],
        'SR' => ['SR', 'BS'],
        'SH' => ['HR', 'SR', 'BS'],
        'MO' => ['RO'],
        'IW' => ['HE'],
        'IN' => ['ID'],
    ];

    /**
     * @param ?string $language The most likely language, or null when nothing could be read.
     * @param float $confidence From 0 to 1.
     * @param ?string $runnerUp The next most likely language, or null when no other scored.
     * @param float $runnerUpRatio The runner-up's score as a share of the leader's, from 0 to 1.
     */
    public function __construct(
        public ?string $language,
        public float $confidence,
        public ?string $runnerUp,
        public float $runnerUpRatio,
        public LanguageEvidence $evidence,
    ) {}

    /**
     * The detection of a subtitle with no visible text, which reads no language, so the page that
     * keeps it and the task that checks languages both call the subtitle blank.
     */
    public static function blank(): self
    {
        return new self(null, 0.0, null, 0.0, LanguageEvidence::Blank);
    }

    /** A detection for a text with nothing to read. */
    public static function undetermined(): self
    {
        return new self(null, 0.0, null, 0.0, LanguageEvidence::TooShort);
    }

    /**
     * The language the text reads as when it was long enough to name one, even when the
     * detector is not sure of it, or null for a text too short to name a language, whose
     * confidence is nothing because of its length, and for one whose words are in no language
     * the detector lists.
     *
     * A caller that offers the likely language of a subtitle with no tag, as the tasks that set
     * the languages of undetermined subtitles do, takes this rather than {@see isReliable()},
     * because Croatian and Bosnian read too alike to tell apart, while a text of a few words
     * names a language by chance.
     */
    public function nameableLanguage(): ?string
    {
        return $this->evidence === LanguageEvidence::TooShort && $this->confidence <= 0.0 ? null : $this->language;
    }

    public function isReliable(): bool
    {
        return $this->language !== null && $this->confidence >= self::RELIABLE_CONFIDENCE;
    }

    /**
     * Whether a tag names the detected language.
     *
     * `NO` agrees with `NB` and `NN`, and `BS` with `HR` or `SR`. See {@see agreeingLanguages()}.
     */
    public function agreesWith(?string $iso2): bool
    {
        if ($this->language === null || $iso2 === null) {
            return false;
        }

        return in_array($this->language, self::agreeingLanguages($iso2), true);
    }

    /**
     * The detected languages that agree with an ISO2 tag, uppercase.
     *
     * @return non-empty-list<string>
     */
    public static function agreeingLanguages(string $iso2): array
    {
        $tag = strtoupper(trim($iso2));

        return self::SAME_LANGUAGE[$tag] ?? [$tag];
    }
}
