<?php

declare(strict_types=1);

namespace App\Library\MetadataChoices;

/** The metadata choices of a set of titles, read once. A title with none of its own has the install's. */
final readonly class MetadataChoiceSet
{
    /**
     * @param array<int, ResolvedMetadataChoices> $byTitle The titles whose choices are not the install's alone, by id.
     * @param array<int, list<string>> $parts The parts each title chose itself, as {@see MetadataChoicePart} values, by id.
     */
    public function __construct(
        public ResolvedMetadataChoices $install,
        public array $byTitle = [],
        private array $parts = [],
    ) {}

    public function for(int $mediaTitleId): ResolvedMetadataChoices
    {
        return $this->byTitle[$mediaTitleId] ?? $this->install;
    }

    /** @return list<string> */
    public function partsOf(int $mediaTitleId): array
    {
        return $this->parts[$mediaTitleId] ?? [];
    }
}
