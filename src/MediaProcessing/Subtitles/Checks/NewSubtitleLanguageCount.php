<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * One language of the rows the New Subtitles page lists, with how many rows it has, for the
 * page's Language filter, which offers the most common languages first.
 */
final readonly class NewSubtitleLanguageCount
{
    /** @param string|null $code An uppercase two-letter code, or null for the rows that name no language. */
    public function __construct(
        public ?string $code,
        public int $count,
    ) {}
}
