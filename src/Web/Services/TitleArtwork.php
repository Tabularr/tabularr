<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Library\Artwork\ArtworkFrom;

/**
 * A title's, a season's or an episode's artwork addresses by kind, and the source each comes from,
 * as {@see TitleArtworkUrls} chose them.
 */
final readonly class TitleArtwork
{
    /**
     * @param array<string, string> $urls Kind to address, '' for a kind no source holds.
     * @param array<string, ArtworkFrom> $sources Kind to the source its address comes from.
     */
    public function __construct(
        public array $urls,
        public array $sources = [],
    ) {}

    public function url(string $type): string
    {
        return $this->urls[$type] ?? '';
    }

    /** The source a kind's address comes from, {@see ArtworkFrom::Nothing} for a kind without one. */
    public function from(string $type): ArtworkFrom
    {
        return $this->sources[$type] ?? ArtworkFrom::Nothing;
    }
}
