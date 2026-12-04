<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * When a connection's tag sync runs: after the connection's own sync, or on its interval.
 *
 * The values are the `schedule_kind` column of `tag_sync_connections`, whose CHECK
 * constraint names the same two strings.
 */
enum TagSyncSchedule: string
{
    case WithApp = 'with_app';
    case Own = 'own';
}
