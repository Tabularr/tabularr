<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\ImageCache\ArtworkCacheStore;

/**
 * The artwork cache key prefixes of the images a metadata provider supplied, so the pages that
 * cache them and {@see MetadataProviderImageExpiry} name them alike.
 */
final class MetadataProviderImageKeys
{
    /** A title's, a season's or an episode's image, followed by the title id and what it shows. */
    public const string TITLE_PREFIX = ArtworkCacheStore::PROVIDER_PREFIX . '_';

    /** A person's photo, followed by the person id. */
    public const string PERSON_PREFIX = ArtworkCacheStore::PROVIDER_PREFIX . '-person:';

    /** A match candidate's poster, followed by the provider type and the image path. */
    public const string CANDIDATE_PREFIX = ArtworkCacheStore::PROVIDER_PREFIX . '-candidate:';

    /** Every prefix, for a purge that deletes all of them. */
    public const array ALL_PREFIXES = [self::TITLE_PREFIX, self::PERSON_PREFIX, self::CANDIDATE_PREFIX];
}
