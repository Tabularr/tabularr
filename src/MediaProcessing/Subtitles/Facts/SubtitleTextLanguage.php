<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagCheck;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;

/**
 * How the language a subtitle's text reads as compares with the language of its tag, for a row of
 * New Subtitles.
 *
 * The verdict is the one {@see \App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker}
 * gives the task that checks subtitle languages, under the same certainty rule, so the page says
 * something of a subtitle exactly when the task lists it. It warns about a subtitle tagged with the
 * wrong language, and notes the language of a subtitle with no tag whose text reads clearly as one,
 * which asks for no look, because a missing tag is not a wrong one. A subtitle whose language could
 * not be told and one whose tag names a language the detector cannot read say nothing.
 */
final readonly class SubtitleTextLanguage
{
    /**
     * @param string $tagged the name of the language the tag names, such as English
     * @param string $readsAs the name of the language the text reads as, such as Spanish
     * @param string $readsAsCode the lowercase ISO 639-1 code of that language, such as es, or empty when the text was not told
     */
    public function __construct(
        public LanguageTagVerdict $verdict,
        public string $tagged,
        public string $readsAs,
        public string $readsAsCode = '',
    ) {}

    /**
     * The comparison of a check, named in words.
     *
     * @param callable(string): string $tagName the name of the language a tag names, such as English for `eng`
     * @param callable(string): string $languageName the name of an uppercase two-letter code, such as Spanish for `ES`
     */
    public static function of(LanguageTagCheck $check, callable $tagName, callable $languageName): self
    {
        $detected = $check->detection?->language;

        return new self($check->verdict, $tagName($check->tag), $detected === null ? '' : $languageName($detected), $detected === null ? '' : strtolower($detected));
    }

    /** Whether the row warns that the text is not in the language of its tag. */
    public function warns(): bool
    {
        return $this->verdict === LanguageTagVerdict::Mislabeled;
    }

    /** Whether the row notes the language of a subtitle with no tag, whose text reads clearly as one. */
    public function notes(): bool
    {
        return $this->verdict === LanguageTagVerdict::Untagged;
    }

    /**
     * The row's short label: "Reads as Spanish" for a subtitle tagged with another language, and
     * "Spanish, no tag" for a subtitle with no tag, so a row with no tag never wears the label of
     * the rows Reads as Another Language holds. A language whose name leaves the label past the
     * three words and 20 characters of CODING_STANDARDS "Alert labels", such as Scottish Gaelic,
     * reads Wrong language, or No language tag for a subtitle with no tag, and the sentence names it.
     */
    public function label(): string
    {
        $label = $this->notes() ? $this->readsAs . ', no tag' : 'Reads as ' . $this->readsAs;
        if ($this->readsAs !== '' && mb_strlen($label) <= 20 && !str_contains($this->readsAs, ' ')) {
            return $label;
        }

        return $this->notes() ? 'No language tag' : 'Wrong language';
    }

    /** The whole sentence of the label's tooltip and of Edit Subtitles' strip. */
    public function sentence(): string
    {
        return $this->notes()
            ? 'This subtitle has no language tag, and its text reads as ' . $this->readsAs . '.'
            : 'This subtitle is tagged ' . $this->tagged . ', but its text reads as ' . $this->readsAs . '.';
    }
}
