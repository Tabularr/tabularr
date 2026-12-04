<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

/**
 * What became of one app tag write that Edit Title Tags made.
 *
 * `UndoneByLink` is a write the app kept that a link here sends back the other way after
 * Save, because another owner of the linked tag remains on the title.
 */
enum AppTagWriteStatus: string
{
    case Kept = 'kept';
    case Reverted = 'reverted';
    case Failed = 'failed';
    case UndoneByLink = 'undone_by_link';
}
