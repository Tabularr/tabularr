<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * What a restore of a file says it does, in the confirmation of every page that restores one: the
 * Trash page's Restore This File, File History's Restore This Version, and the Task Monitor's
 * Restore Original.
 */
final class RestoreDetail
{
    /**
     * A video that Split Multi-Episode Files split comes back in place of its parts, so the parts
     * and the files named for them leave, and the files named after it come back with it.
     */
    public const string SPLIT_ORIGINAL = 'This file goes back to its old path. Its parts and the subtitle files, NFO files, and thumbnails named for them move to the trash,'
        . ' and its own subtitle files, NFO file, and thumbnail come back. Any other file at that path moves to the trash too.'
        . ' Your media managers and media servers are told.';

    private function __construct() {}
}
