<?php

declare(strict_types=1);

namespace App\Web\Presenters\MediaInfoCompare;

/**
 * One field of a track as each version reads it. An empty value means the version has none.
 *
 * `$expected` marks a difference that says nothing about the track, so it never makes the
 * track read as changed: a bit rate a split part measures over its shorter length, or a flag
 * one side's container does not store.
 */
final readonly class CompareField
{
    public function __construct(
        public string $key,
        public string $label,
        public string $before,
        public string $after,
        public bool   $expected = false,
    ) {}

    public function changed(): bool
    {
        return $this->before !== $this->after;
    }

    /** Whether this field makes its track read as changed. */
    public function counts(): bool
    {
        return $this->changed() && !$this->expected;
    }
}
