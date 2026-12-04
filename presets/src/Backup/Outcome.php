<?php

declare(strict_types=1);

namespace PresetSite\Backup;

/**
 * What became of a copy that was to be made, and a sentence about it.
 */
final readonly class Outcome
{
    private function __construct(
        public bool $isGood,
        public string $says,
    ) {}

    public static function good(string $says): self
    {
        return new self(true, $says);
    }

    public static function bad(string $says): self
    {
        return new self(false, $says);
    }
}
