<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Drawings\DrawSeal;
use PresetSite\Submissions\License;

/**
 * What the page of the rules shows.
 */
final readonly class RulesView
{
    public function limit(): string
    {
        return intdiv(DrawSeal::MAX_BYTES, 1024) . ' KB';
    }

    /**
     * @return list<License>
     */
    public function licenses(): array
    {
        return License::cases();
    }
}
