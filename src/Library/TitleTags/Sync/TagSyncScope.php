<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * Which remote tags a connection syncs: all of them, all but the filtered, or only those.
 *
 * The values are the `scope_kind` column of `tag_sync_connections`, whose CHECK constraint
 * names the same three strings.
 */
enum TagSyncScope: string
{
    case All = 'all';
    case Except = 'except';
    case Only = 'only';
}
