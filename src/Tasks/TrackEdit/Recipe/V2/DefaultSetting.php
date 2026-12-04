<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

/**
 * Default track for one track type. `language` is a lowercase ISO 639-1 code, set only in
 * the A Language mode. `position` counts the kept tracks of the type from 1 after Order, set
 * only in the Track Number mode, where a forced subtitle passes the default to the next one.
 */
final readonly class DefaultSetting
{
    /** The highest track number the setting accepts. */
    public const int MAX_POSITION = 99;

    public function __construct(
        public DefaultMode $mode = DefaultMode::Leave,
        public ?string $language = null,
        public ?int $position = null,
    ) {}

    public function isLeave(): bool
    {
        return $this->mode === DefaultMode::Leave;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->mode === DefaultMode::Language) {
            return ['mode' => $this->mode->value, 'language' => $this->language];
        }
        if ($this->mode === DefaultMode::Position) {
            return ['mode' => $this->mode->value, 'position' => $this->position];
        }

        return ['mode' => $this->mode->value];
    }
}
