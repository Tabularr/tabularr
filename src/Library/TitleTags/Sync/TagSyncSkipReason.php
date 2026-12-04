<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/** Why a sync plan leaves a new remote tag out. */
enum TagSyncSkipReason: string
{
    /** The user unlinked it, a `tag_remote_skips` row of kind `unlinked`. */
    case Unlinked = 'unlinked';

    /** The user skipped it on the review list, a `tag_remote_skips` row of kind `skipped`. */
    case Skipped = 'skipped';

    /** A filter of an All Except connection matches it. */
    case Filter = 'filter';

    /** No filter of an Only Matching connection matches it. */
    case NoFilterMatch = 'no_filter_match';

    /** A filter could not be checked against it, such as a regular expression past its limit. */
    case FilterFailed = 'filter_failed';

    /** The tag it would link to is one the user archived. */
    case ArchivedHere = 'archived_here';

    /** Its name cannot be a tag label. */
    case InvalidName = 'invalid_name';
}
