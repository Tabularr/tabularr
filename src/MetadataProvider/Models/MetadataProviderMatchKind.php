<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * How a title found its metadata provider id, stored in `metadataprovider_titles.match_kind`.
 *
 * The cases follow the order a title's id is looked for, first answer wins. A `Search` match
 * gives the canonical merge no title, year or id until a person confirms it, because a wrong
 * search match would otherwise reach file names on disk.
 */
enum MetadataProviderMatchKind: string
{
    /** A person confirmed the match. Nothing replaces it. */
    case User = 'user';

    /** A media manager, a media server, or the title's NFO file holds the provider's own id. */
    case SourceId = 'source_id';

    /** A source holds another scheme's id, which the provider converted. */
    case ConvertedId = 'converted_id';

    /** The title folder carries an id token. */
    case FolderId = 'folder_id';

    /** The matcher found the title by name and year. */
    case Search = 'search';

    /** Whether the match may feed the title, year and ids to the canonical merge. */
    public function feedsIdentity(): bool
    {
        return $this !== self::Search;
    }
}
