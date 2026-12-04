<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * Whether a connection's tag sync only reads the app or also writes tags to it.
 *
 * The values are the `direction_kind` column of `tag_sync_connections`, whose CHECK
 * constraint names the same two strings.
 */
enum TagSyncDirection: string
{
    case Pull = 'pull';
    case Both = 'both';
}
