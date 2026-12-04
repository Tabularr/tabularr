<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * A subtitle's language tag compared with the language of its text, built by `LanguageTagChecker`.
 *
 * `detection` is null only for an `Unchecked` tag, because the text is not read then.
 */
final readonly class LanguageTagCheck
{
    public function __construct(
        public LanguageTagVerdict $verdict,
        public string $tag,
        public ?LanguageDetection $detection = null,
    ) {}
}
