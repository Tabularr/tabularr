<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * What happens to the tag of a link whose remote tag the app deleted. The link itself is
 * removed in every case.
 */
enum TagRemoteDeleteOutcome: string
{
    /** The tag is archived as deleted in that connection. */
    case Archive = 'archive';

    /** The tag stays as it is. */
    case Keep = 'keep';

    /** The tag is deleted, because nothing else uses it. */
    case Delete = 'delete';

    /** Another link still holds the tag, so it stays. */
    case HeldByLink = 'held_by_link';

    /** Delete was chosen but the tag is still used, so it is archived instead. */
    case ArchiveInsteadOfDelete = 'archive_instead_of_delete';
}
