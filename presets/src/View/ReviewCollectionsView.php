<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Accounts\Session;
use PresetSite\Collections\Collection;
use PresetSite\Reviews\Reason;

/**
 * The review's collections: those that wait, to approve or refuse, and those that show, to take down.
 */
final readonly class ReviewCollectionsView
{
    /**
     * @param list<Collection> $waiting
     * @param list<Collection> $shown
     * @param array<string, array{name: string, kind: string}> $names The name and kind of each preset they name, by id.
     */
    public function __construct(
        public ReviewTabs $tabs,
        private Session $session,
        public array $waiting,
        public array $shown,
        public string $problem,
        public bool $isReadOnly,
        private array $names = [],
    ) {}

    /** A preset a collection names, as the review shows it, such as "Style: Cinema HDR", or its id when it is gone. */
    public function presetText(string $id): string
    {
        $named = $this->names[$id] ?? null;

        return $named === null ? $id . ', not public any more' : $named['kind'] . ': ' . $named['name'];
    }

    public function formToken(): string
    {
        return $this->session->formToken();
    }

    /**
     * @return list<Reason>
     */
    public function reasons(): array
    {
        return Reason::choices();
    }

    public function actionUrl(Collection $collection, string $what): string
    {
        return ReviewTabs::COLLECTIONS . '/' . $collection->id . '/' . $what;
    }
}
