<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe;

/**
 * One typed predicate in a recipe condition tree.
 */
final readonly class TrackCondition
{
    public function __construct(
        public string $field,
        public string $operator,
        public mixed $value,
    ) {}
}
