<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

use App\Library\TitleTags\Models\TitleTag;

/**
 * One tag of a set as an import would add it: new, or with the tag here that has its name and the
 * label Rename offers first.
 */
final readonly class TagSetPlannedTag
{
    public function __construct(
        public TagSetTag $tag,
        public ?TitleTag $taken,
        public string $rename,
    ) {}
}
