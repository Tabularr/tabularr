<?php

declare(strict_types=1);

namespace App\Library\Artwork;

/**
 * Where a page's image of a title comes from, as {@see TitleArtworkFacts::from()} decides it.
 */
enum ArtworkFrom: string
{
    /** The media managers and media servers, which the artwork route asks in the title's order. */
    case Sources = 'sources';

    /** The title's metadata providers, which the artwork route asks with `source=provider`. */
    case Provider = 'provider';

    /** No source, so the page draws the empty frame. */
    case Nothing = '';
}
