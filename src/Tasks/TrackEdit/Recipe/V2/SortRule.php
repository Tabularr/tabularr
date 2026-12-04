<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

/**
 * One rule of Order. A language or format rule ranks tracks by `values`, top value first,
 * and every other rule sorts in `direction`.
 */
final readonly class SortRule
{
    /**
     * @param list<string> $values
     */
    public function __construct(
        public SortCriterion $by,
        public array $values = [],
        public ?SortDirection $direction = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->by->ranksByValues()) {
            return ['by' => $this->by->value, 'values' => $this->values];
        }

        return ['by' => $this->by->value, 'direction' => $this->direction?->value];
    }
}
