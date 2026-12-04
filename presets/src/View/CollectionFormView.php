<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Session;
use PresetSite\Collections\Collection;

/**
 * The form that sends a collection, with what was typed and what is wrong, and the person's own collections.
 */
final readonly class CollectionFormView
{
    /**
     * @param array<string, string> $problems What is wrong, by field.
     * @param list<Collection>      $mine     The person's own collections, the newest first.
     * @param list<string>          $hidden   The ids of those of them that were approved and are hidden, because fewer than two of their presets still show.
     */
    public function __construct(
        private Session $session,
        public string $login,
        public bool $isOperator,
        public array $mine,
        public string $name = '',
        public string $description = '',
        public string $presets = '',
        public bool $isProjects = false,
        private array $problems = [],
        private array $hidden = [],
    ) {}

    public function problem(string $field): string
    {
        return $this->problems[$field] ?? '';
    }

    public function formToken(): string
    {
        return $this->session->formToken();
    }

    /** Where one of the person's own stands, such as "Waits for approval". */
    public function stateText(Collection $collection): string
    {
        return match (true) {
            in_array($collection->id, $this->hidden, true) => 'Hidden while fewer than two of its presets are public',
            default                                        => match ($collection->state) {
                Collection::APPROVED => 'Public',
                Collection::WAITING  => 'Waits for approval',
                default              => 'Not shown',
            },
        };
    }
}
