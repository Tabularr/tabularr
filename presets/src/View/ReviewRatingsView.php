<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Person;
use PresetSite\Ratings\BurstKind;

/**
 * What the reviewer's page of ratings shows: the bursts the last night listed.
 */
final readonly class ReviewRatingsView
{
    /**
     * @param list<array{kind: BurstKind, preset: string, name: string, author: Person|null, foundAt: string, people: list<array{person: Person, isVoid: bool}>}> $bursts
     */
    public function __construct(
        public ReviewTabs $tabs,
        public array $bursts,
    ) {}
}
