<?php

declare(strict_types=1);

namespace App\MediaTable\OnlinePresets;

/**
 * The website's list as Tabularr read it, and whether it was cut, which it is when the website names more parts
 * or more presets than Tabularr reads, so the oldest presets of the website are not in it.
 */
final readonly class OnlinePresetList
{
    /** @param list<OnlinePresetEntry> $presets */
    public function __construct(
        public array $presets,
        public bool $isCut,
    ) {}
}
