<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/** What a sync plan does with one remote tag or one link. */
enum TagSyncRowKind: string
{
    /** A new remote tag is linked to a tag here or to a new tag. */
    case Import = 'import';

    /** A new remote tag waits on the review list, and nothing is written. */
    case Review = 'review';

    /** A new remote tag is left out, for the reason the row names. */
    case Skip = 'skip';

    /** A link's remote name follows the app's new name for its tag. */
    case Rename = 'rename';

    /** A link's remote tag is gone from the app, handled by its Deleted in the app choice. */
    case RemoteDeleted = 'remote_deleted';
}
