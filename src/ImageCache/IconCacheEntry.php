<?php

declare(strict_types=1);

namespace App\ImageCache;

/**
 * A cached icon lookup outcome: either the bytes and their type, or the recorded fact that
 * the catalog has none.
 *
 * The type exists so {@see \App\ImageCache\IconCacheStore::read()} answers three things
 * rather than two: here is the icon, the catalog was asked and has none, and, as a null
 * entry, the catalog has never been asked. Folding the middle answer into the last one
 * makes a misspelled icon name a fetch on every row that shows it.
 */
final readonly class IconCacheEntry
{
    private function __construct(
        /** Null when this entry records a miss. */
        public ?string $body,
        public string  $contentType,
    ) {}

    public static function body(string $body, string $contentType): self
    {
        return new self($body, $contentType);
    }

    /** The catalog was asked and had nothing. */
    public static function miss(): self
    {
        return new self(null, '');
    }

    /**
     * The assertion lets a caller write `isMiss()` and still reach `body` without a second
     * null check, because the two are the same fact.
     *
     * @phpstan-assert-if-false !null $this->body
     */
    public function isMiss(): bool
    {
        return $this->body === null;
    }
}
