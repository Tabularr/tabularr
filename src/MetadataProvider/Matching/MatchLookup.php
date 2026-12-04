<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

use App\Config\Model\MediaKind;
use App\MetadataProvider\Models\MetadataProviderCandidate;

/**
 * Where the matcher's searches and detail reads are answered: a provider connection, or the
 * calibration's cache of one.
 *
 * Both methods answer keyed as the requests are, and leave out a request that got no answer,
 * so a missing key means unknown rather than nothing.
 */
interface MatchLookup
{
    /**
     * The forms a name that finds nothing as written is searched in, in order.
     *
     * @return list<MatchQueryForm>
     */
    public function retries(): array;

    /**
     * The candidates of each search, in the provider's own order, an empty list when it found none.
     *
     * @param array<int, array{kind: MediaKind, name: string, year: ?int}> $requests
     * @return array<int, list<MetadataProviderCandidate>>
     */
    public function search(array $requests): array;

    /**
     * Each title's details, or null when the provider holds no title under the id.
     *
     * @param array<int, array{kind: MediaKind, id: string}> $requests
     * @return array<int, ?MatchDetail>
     */
    public function details(array $requests): array;
}
