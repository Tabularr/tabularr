<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Reviews\Decision;

/**
 * What the log on the review page shows.
 */
final readonly class ReviewLogView
{
    /**
     * @param list<Decision> $decisions
     */
    public function __construct(
        public ReviewTabs $tabs,
        public array $decisions,
        public Pager $pager,
    ) {}
}
