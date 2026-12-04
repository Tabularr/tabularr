<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Reviews\ReviewList;
use PresetSite\Submissions\Submission;

/**
 * What a list of versions on the review page shows.
 */
final readonly class ReviewListView
{
    /**
     * @param list<Submission> $versions
     */
    public function __construct(
        public ReviewTabs $tabs,
        public ReviewList $list,
        public array $versions,
        public Pager $pager,
    ) {}

    /** What a version is, such as "Version 3 of a public preset". */
    public function what(Submission $version): string
    {
        return match (true) {
            $version->number === 1                        => 'A new preset',
            $version->hasPublic && !$version->isPublic    => "Version {$version->number} of a public preset",
            default                                       => "Version {$version->number}",
        };
    }

    public function when(Submission $version): string
    {
        return $this->list === ReviewList::Waiting ? 'sent ' . $version->sent() : $version->decided();
    }
}
