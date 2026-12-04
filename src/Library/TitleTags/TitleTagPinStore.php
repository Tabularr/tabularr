<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Models\Result;

/**
 * Port for a user preference that pins a title tag by stable key.
 *
 * A pin is a reference to a tag, the same kind of thing a saved filter preset holds,
 * so a merge moves it rather than dropping it. Implementations participate in the
 * media write transaction used for merges, so a pin and the assignments it points at
 * move as one operation.
 */
interface TitleTagPinStore
{
    /**
     * Repoint every pin naming the source key at the target key.
     *
     * @return Result<int> Number of pins rewritten, 0 when the source was not pinned.
     */
    public function replacePinnedTitleTag(string $sourceTagKey, string $targetTagKey): Result;
}
