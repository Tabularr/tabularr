<?php

declare(strict_types=1);

namespace App\Web\Help;

use App\Web\Config\Icon;

/**
 * One group of help pages, as a `_group.md` header names, describes and orders it.
 */
final readonly class HelpGroup
{
    /**
     * @param string $description The group's one line, which the Help page shows under its title.
     * @param Icon $icon The group's icon, `Icon::Help` when its header names none the app has.
     * @param list<HelpPageEntry> $pages
     * @param HelpPageEntry|null $overview The group's own page, which lists its pages.
     */
    public function __construct(
        public string $slug,
        public string $title,
        public string $description,
        public Icon $icon,
        public array $pages,
        public ?HelpPageEntry $overview = null,
    ) {}
}
