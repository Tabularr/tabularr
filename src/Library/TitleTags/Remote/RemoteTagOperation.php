<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

/**
 * What a push does to one remote tag on one remote item.
 *
 * The values are also the `send_operation` column of `tag_mapping_titles`, whose CHECK
 * constraint names the same two strings.
 */
enum RemoteTagOperation: string
{
    case Add = 'add';
    case Remove = 'remove';
}
