<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

use App\Library\TitleTags\Models\TagGroup;

/** One group of a set as an import would add it, or the group here of the same name it joins. */
final readonly class TagSetPlannedGroup
{
    public function __construct(
        public TagSetGroup $group,
        public ?TagGroup $here,
    ) {}
}
