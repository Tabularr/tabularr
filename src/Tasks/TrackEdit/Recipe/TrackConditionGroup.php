<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe;

/**
 * Nested ALL/ANY/NOT condition group.
 *
 * @phpstan-type TrackConditionNode TrackCondition|TrackConditionGroup
 */
final readonly class TrackConditionGroup
{
    /**
     * @param list<TrackCondition|self> $children
     */
    public function __construct(
        public string $combinator,
        public bool $negated,
        public array $children,
    ) {}
}
