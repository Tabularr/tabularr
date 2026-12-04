<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * What a connection's tag sync does with a remote tag the app has not linked yet.
 *
 * The values are the `sync_kind` column of `tag_sync_connections`, whose CHECK constraint
 * names the same three strings.
 */
enum TagSyncMode: string
{
    case Off = 'off';
    case Review = 'review';
    case Automatic = 'automatic';
}
