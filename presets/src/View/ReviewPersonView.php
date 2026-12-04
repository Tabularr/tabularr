<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Session;
use PresetSite\Reviews\Author;
use PresetSite\Reviews\Decision;
use PresetSite\Reviews\Reason;
use PresetSite\Submissions\Submission;

/**
 * What the reviewer's page of one person shows.
 */
final readonly class ReviewPersonView
{
    /**
     * @param list<Submission>                                           $versions
     * @param list<Decision>                                             $decisions
     * @param array{madeAt: string, reason: Reason|null, note: string}|null $block
     * @param list<array{preset: string, name: string, stars: int, ratedAt: string}> $ratings What the person rated, the newest first.
     */
    public function __construct(
        public ReviewTabs $tabs,
        private Session $session,
        public Author $author,
        public array $versions,
        public array $decisions,
        public ?array $block,
        public bool $isReadOnly,
        public array $ratings = [],
    ) {}

    public function formToken(): string
    {
        return $this->session->formToken();
    }

    public function url(): string
    {
        return ReviewTabs::PEOPLE . '/' . $this->author->person->id;
    }

    /** Whether the page offers to change whether the account's ratings count. */
    public function canVoid(): bool
    {
        return !$this->isReadOnly && ($this->ratings !== [] || $this->author->isVoid);
    }

    /** Whether the page offers to block the account, which nobody's own page does. */
    public function canBlock(): bool
    {
        return $this->block === null && !$this->isReadOnly && $this->session->person->id !== $this->author->person->id;
    }
}
