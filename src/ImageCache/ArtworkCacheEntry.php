<?php

declare(strict_types=1);

namespace App\ImageCache;

/**
 * A cached artwork lookup outcome: either the image, or the recorded fact that
 * upstream has none.
 *
 * The type exists so {@see \App\ImageCache\ArtworkCacheStore::read()} can return
 * three answers rather than two: here is the image, upstream was asked and has none,
 * and, as a null entry, upstream has never been asked. Folding the middle answer into
 * the last one makes every page load repeat a 25-request upstream walk for every
 * artwork-less title.
 */
final readonly class ArtworkCacheEntry
{
    private function __construct(
        /** Null when this entry records a miss. */
        public ?CoverImage $image,
    ) {}

    public static function image(CoverImage $image): self
    {
        return new self($image);
    }

    /** Upstream was asked and had nothing. */
    public static function miss(): self
    {
        return new self(null);
    }

    /**
     * The assertion lets a caller write `isMiss()` and still reach `image` without a
     * second null check, because the two are the same fact.
     *
     * @phpstan-assert-if-false !null $this->image
     */
    public function isMiss(): bool
    {
        return $this->image === null;
    }
}
