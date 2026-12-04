<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * What happens to a linked tag once the app deletes its remote tag.
 *
 * The values are the `remote_delete_kind` column of `tag_sync_connections`, whose CHECK
 * constraint names the same three strings.
 */
enum TagRemoteDeleteAction: string
{
    case Archive = 'archive';
    case Keep = 'keep';
    case Delete = 'delete';
}
