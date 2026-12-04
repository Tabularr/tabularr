<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\SettingsDestination;

/**
 * The name and description of Read NFO Files for new library paths, the choice stored as
 * `library.new_paths_read_nfo`. Setup's Connections step and Settings → Scanning both offer
 * it, and both take its words from here, so a person reads the same choice in both places.
 */
final class NewPathNfoChoice
{
    /** The setting the choice stores. */
    public const string KEY = 'library.new_paths_read_nfo';

    /** The choice's name. */
    public const string LABEL = 'Read NFO Files';

    /** The description under the name, as HTML because it links to Settings → Libraries. */
    public static function descriptionHtml(): string
    {
        return 'A scan reads the NFO files beside your videos and in title and artist folders, and what they say fills in the titles. '
            . 'The files are never changed. Each library path you add from now on starts with this choice, and '
            . AppLink::html(SettingsDestination::Libraries) . ' shows each path\'s own setting.';
    }
}
