<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

/**
 * The part of a metadata provider's edit page that holds one kind of a title's data, which a
 * provider's descriptor names in its `editPages`. A provider that has no page of its own for a
 * kind of data opens its edit page, `Main`, for it.
 */
enum ProviderEditPage: string
{
    /** The edit page itself, where its first section opens. */
    case Main = 'main';

    /** The title's names in other languages and its other names, which TMDB calls alternative titles. */
    case Names = 'names';

    /** The title's year, runtime, original language, and its other primary facts. */
    case Facts = 'facts';

    /** The other orders of a series' episodes, which TMDB keeps as episode groups. */
    case EpisodeGroups = 'episode_groups';

    /** The ids of the title on other sites, such as TheTVDB and IMDb. */
    case Ids = 'ids';

    /** The title's content ratings. */
    case Ratings = 'ratings';

    /** A series' seasons and their episodes. */
    case Seasons = 'seasons';
}
