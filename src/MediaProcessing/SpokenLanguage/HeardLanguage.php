<?php

declare(strict_types=1);

namespace App\MediaProcessing\SpokenLanguage;

/**
 * What {@see SpokenLanguageListener} heard in one audio track: the language every stretch with
 * speech agreed on, as a lowercase ISO 639-1 code, or null with the reason no language was heard.
 *
 * `$why` is a clause that follows "because", empty when a language was heard. `$stretches` holds
 * the language heard in each stretch that had enough speech, in the order they were heard, so a
 * report can say what disagreed.
 */
final readonly class HeardLanguage
{
    /** @param list<string> $stretches */
    private function __construct(
        public ?string $language,
        public string $why,
        public array $stretches,
    ) {}

    /** @param list<string> $stretches */
    public static function heard(string $language, array $stretches): self
    {
        return new self($language, '', $stretches);
    }

    /** @param list<string> $stretches */
    public static function nothing(string $why, array $stretches = []): self
    {
        return new self(null, $why, $stretches);
    }
}
