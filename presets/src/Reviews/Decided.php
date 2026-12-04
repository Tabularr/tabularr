<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

/**
 * What a reviewer decided, as the log keeps it.
 */
enum Decided: string
{
    case Approve = 'approve';

    /** Approved with edits of the reviewer's. */
    case Edit = 'edit';
    case Refuse = 'refuse';
    case Remove = 'remove';
    case Block = 'block';
    case Unblock = 'unblock';

    /** Removed after reports. */
    case Uphold = 'uphold';

    /** The reports had nothing in them. */
    case Dismiss = 'dismiss';

    /** Reports do not hide it, and that it ended. */
    case Fine = 'fine';
    case NotFine = 'not-fine';

    /** The account's ratings do not count, and that it ended. */
    case Void = 'void';
    case Unvoid = 'unvoid';

    /** Another release is shown. */
    case Release = 'release';

    /** A collection shows, is refused, or is taken down. */
    case Collect = 'collect';
    case CollectRefuse = 'c-refuse';
    case CollectRemove = 'c-remove';

    public function label(): string
    {
        return match ($this) {
            self::Approve => 'Approved',
            self::Edit    => 'Approved with edits',
            self::Refuse  => 'Refused',
            self::Remove  => 'Removed',
            self::Block   => 'Blocked the account',
            self::Unblock => 'Unblocked the account',
            self::Uphold  => 'Removed after reports',
            self::Dismiss => 'Found nothing in reports',
            self::Fine    => 'Marked as fine',
            self::NotFine => 'Not marked as fine any more',
            self::Void    => 'Voided the ratings of the account',
            self::Unvoid  => 'Counted the ratings of the account again',
            self::Release => 'Switched to the release',
            self::Collect       => 'Approved the collection',
            self::CollectRefuse => 'Refused the collection',
            self::CollectRemove => 'Took the collection down',
        };
    }
}
