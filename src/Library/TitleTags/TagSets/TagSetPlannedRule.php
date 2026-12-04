<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

/** One rule of a set as an import would add it, off, under the name it is saved by here. */
final readonly class TagSetPlannedRule
{
    public function __construct(
        public TagSetRule $rule,
        public string $savedAs,
    ) {}
}
