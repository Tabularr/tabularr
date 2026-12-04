<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * What a subtitle file's name claims about it: language and flags.
 *
 * `language` is the tag as the name spells it, with a region, such as `pt-BR`. `languageCode`
 * is its two-letter code in lower case. Both are empty when the name names no language.
 */
final readonly class SubtitleNameTags
{
    public function __construct(
        public string $extension,
        public string $language,
        public string $languageCode,
        public bool $forced,
        public bool $hearingImpaired,
        public bool $commentary,
        public bool $default,
    ) {}
}
