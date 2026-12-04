<?php

declare(strict_types=1);

namespace PresetSite\Drawings;

/**
 * Why a preset was not drawn.
 */
final readonly class DrawRefusal
{
    /**
     * @param list<string>   $sentences What is wrong with the preset, or what a person reads of the fault.
     * @param DrawFault|null $fault     The fault of the site, or null when the preset is refused.
     */
    public function __construct(
        public array $sentences,
        public ?DrawFault $fault = null,
    ) {}
}
