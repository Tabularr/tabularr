<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

/**
 * Missing Languages for one track type. `language` is a lowercase ISO 639-1 code, set only
 * in the A Language mode.
 */
final readonly class MissingLanguageSetting
{
    public function __construct(
        public MissingLanguageMode $mode = MissingLanguageMode::Leave,
        public ?string $language = null,
    ) {}

    public function isLeave(): bool
    {
        return $this->mode === MissingLanguageMode::Leave;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->mode === MissingLanguageMode::Language) {
            return ['mode' => $this->mode->value, 'language' => $this->language];
        }

        return ['mode' => $this->mode->value];
    }
}
