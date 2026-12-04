<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Reviews\Author;

/**
 * What the list of people on the review page shows.
 */
final readonly class ReviewPeopleView
{
    /**
     * @param list<Author> $people
     */
    public function __construct(
        public ReviewTabs $tabs,
        public array $people,
        public Pager $pager,
    ) {}
}
