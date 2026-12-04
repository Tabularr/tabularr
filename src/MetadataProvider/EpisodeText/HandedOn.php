<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

/**
 * What {@see HandOnRule} decides for one field: the value to hand on and the source it is credited
 * to, or the reason it stays out. A field nothing gives has neither.
 */
final readonly class HandedOn
{
    private function __construct(
        public mixed $value,
        public string $source,
        public ?LeftOutReason $leftOut,
    ) {}

    public static function value(mixed $value, string $source): self
    {
        return new self($value, $source, null);
    }

    public static function leftOut(LeftOutReason $reason): self
    {
        return new self(null, '', $reason);
    }

    public static function nothing(): self
    {
        return new self(null, '', null);
    }

    /** The value as trimmed text, or null where nothing is handed on. */
    public function text(): ?string
    {
        $text = is_scalar($this->value) ? trim((string) $this->value) : '';

        return $text === '' ? null : $text;
    }
}
