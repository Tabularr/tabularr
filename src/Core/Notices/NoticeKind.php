<?php

declare(strict_types=1);

namespace App\Core\Notices;

/**
 * The three kinds of row in `notices`, each the one spelling of its key prefix.
 *
 * A key is stored as the prefix followed by the kind's own key, so `task.failures` is stored
 * as `health.task.failures`. See docs/HEALTH.md "Notices".
 */
enum NoticeKind: string
{
    /** An acknowledgment of one occurrence of a health issue. */
    case Health = 'health';

    /** A dismissed help tip at the version the user saw. */
    case Help = 'help';

    /** A refresh an upgrade left owed, removed by a run that covers it. */
    case Refresh = 'refresh';

    /** The text a stored key of this kind starts with. */
    public function prefix(): string
    {
        return $this->value . '.';
    }

    /** The stored key for `$key` of this kind. */
    public function storedKey(string $key): string
    {
        return $this->prefix() . $key;
    }
}
