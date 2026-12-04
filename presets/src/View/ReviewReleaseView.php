<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Session;
use PresetSite\Releases\ReleaseResult;
use PresetSite\Reviews\ReviewRefusal;

/**
 * What a new release does to the presets people made, as the reviewer reads it before the switch.
 */
final readonly class ReviewReleaseView
{
    /**
     * @param string             $shown    The release the site shows.
     * @param string             $uploaded The release of the upload.
     * @param int                $left     How many presets it has not seen.
     * @param array<string, int> $counts   How many it takes in which way, by the result's value.
     * @param list<array{id: string, number: int, name: string, isPublic: bool, result: ReleaseResult, notes: list<string>}> $changed
     */
    public function __construct(
        public ReviewTabs $tabs,
        private Session $session,
        public string $shown,
        public string $uploaded,
        public int $left,
        private array $counts,
        public array $changed,
        public ?ReviewRefusal $refusal,
        public bool $isReadOnly,
    ) {}

    public function formToken(): string
    {
        return $this->session->formToken();
    }

    public function isBehind(): bool
    {
        return $this->shown !== $this->uploaded;
    }

    /**
     * How many presets the release takes in which way.
     *
     * @return array<string, int> By the way's name.
     */
    public function counts(): array
    {
        $counts = [];
        foreach (ReleaseResult::cases() as $result) {
            $counts[$result->label()] = $this->counts[$result->value] ?? 0;
        }

        return [...$counts, 'Not seen yet' => $this->left];
    }
}
