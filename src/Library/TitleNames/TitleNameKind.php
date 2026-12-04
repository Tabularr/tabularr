<?php

declare(strict_types=1);

namespace App\Library\TitleNames;

/**
 * What a `media_title_names` row is to its title. The main title is none of these, because
 * it stays in `media_titles.title` and the names table never holds it.
 */
enum TitleNameKind: string
{
    /** The title in its original language, as Radarr's `originalTitle` gives it. */
    case Original = 'original';

    /** Another name the source matches the title by, such as a scene name or a release name. */
    case Alternate = 'alternate';

    /** The title in one named language, as Sonarr 5's `translations` gives it. */
    case Translation = 'translation';
}
