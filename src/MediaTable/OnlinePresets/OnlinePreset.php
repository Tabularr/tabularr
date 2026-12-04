<?php

declare(strict_types=1);

namespace App\MediaTable\OnlinePresets;

/**
 * One online preset with its file, as the text the website sent.
 */
final readonly class OnlinePreset
{
    public function __construct(
        public OnlinePresetEntry $entry,
        public string $file,
    ) {}
}
