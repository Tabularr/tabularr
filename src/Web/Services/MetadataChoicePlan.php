<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Library\MetadataChoices\MetadataChoices;

/** What saving a change of metadata choices would store, before it is stored. */
final readonly class MetadataChoicePlan
{
    /**
     * @param array<int, MetadataChoices> $after Every title's choices, keyed by title id.
     * @param array<int, true> $changed The titles something changes for.
     * @param array<int, EpisodeOrderPick> $picks The order each series gets, for those that change to one.
     * @param array<int, list<string>> $moved The providers whose episode order moves, keyed by title id.
     * @param list<int> $asked The titles whose language, country, or order changes. A save asks a provider for no other.
     */
    public function __construct(
        public array $after,
        public array $changed,
        public array $picks,
        public array $moved,
        public array $asked = [],
    ) {}
}
