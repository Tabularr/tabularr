<?php

declare(strict_types=1);

namespace App\MetadataProvider\Details;

use App\Library\TitleNames\TitleName;
use App\MetadataProvider\Models\MetadataProviderCredit;

/**
 * The fields a title's answer carries that a connection keeps only while it keeps Detailed, read
 * by `TmdbTitleDetails` and `TvdbTitleDetails` from the same answer the title comes from.
 *
 * The mapper reads them on every fetch, because the answer is in hand and reading it costs no
 * request, and {@see MetadataProviderDetailRows} decides whether they are written. See
 * docs/METADATA_PROVIDERS.md "Detailed rows".
 */
final readonly class MetadataProviderTitleDetails
{
    /**
     * @param list<ProviderRelease> $releases Every release of a movie, in the provider's order.
     * @param list<TitleName> $otherNames Every other name with its language, country, and type, the
     *                                    original title first, which replace the plain names a
     *                                    Standard connection writes.
     * @param list<ProviderTrailer> $trailers TheTVDB's trailers.
     * @param list<ProviderAward> $awards TheTVDB's awards of a movie.
     * @param list<ProviderInspiration> $inspirations The works TheTVDB says a movie is based on.
     * @param array<value-of<LinkSite>, string> $links The address of each site the title names.
     * @param list<MetadataProviderCredit> $people The credits of the {@see DetailRole} roles, or an
     *                                             empty list when the answer carried none.
     */
    public function __construct(
        public array $releases = [],
        public array $otherNames = [],
        public array $trailers = [],
        public array $awards = [],
        public array $inspirations = [],
        public array $links = [],
        public array $people = [],
    ) {}
}
