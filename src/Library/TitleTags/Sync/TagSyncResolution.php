<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * Which tag a new remote tag lands on, in the order TITLE_TAG_SYNC.md "Decision path for one
 * remote tag" tries them.
 */
enum TagSyncResolution: string
{
    /** The tag a removed link on this connection held under the same name. */
    case FormerLink = 'former_link';

    /** The tag another connection links under the same name. */
    case LinkedName = 'linked_name';

    /** The tag here whose label is the remote name. */
    case Label = 'label';

    /** A tag created for it. */
    case Created = 'created';

    /** The tag here the user chose for it in the sync preview. */
    case Chosen = 'chosen';
}
