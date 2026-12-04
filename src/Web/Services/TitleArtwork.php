<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * A title's, a season's or an episode's artwork URLs by kind.
 */
final readonly class TitleArtwork
{
    /**
     * @param array<string, string> $urls Kind to URL, '' for a kind no source holds.
     */
    public function __construct(
        public array $urls,
    ) {}

    public function url(string $type): string
    {
        return $this->urls[$type] ?? '';
    }
}
