<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Models\Result;
use App\ImageCache\ArtworkCacheStore;
use App\Library\Identity\PeopleRepository;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderMatchRepository;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderPassRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;

/**
 * Deletes a metadata provider connection's rows before its type changes:
 * its `metadataprovider_titles` rows, the names it gave titles in `media_title_names`, the
 * credits it wrote in `media_title_people`, the people only those credits named, the record
 * of its last pass, its match attempts and the candidates waiting in Metadata Matches, the
 * ids it could not convert, and the fetches it was owed, which the new type would otherwise
 * spend a request each on.
 *
 * `metadataprovider_title_choices` stays, because a confirmed match is a person's decision and
 * a connection added again finds it. A deletion and Clear Data go through
 * {@see MetadataProviderDataPurge}. Every provider's cached image goes with them, because an
 * image does not say which connection gave it, and another provider's is fetched again.
 */
final readonly class MetadataProviderConnectionPurge implements ConnectionTypeChangePurge
{
    public function __construct(
        private MetadataProviderTitleRepository $rows,
        private PeopleRepository $people,
        private MetadataProviderPassRepository $passes,
        private MetadataProviderMatchRepository $matches,
        private MetadataProviderConversionAbsenceRepository $conversionAbsences,
        private ArtworkCacheStore $artworkCache,
        private MetadataProviderOwedFetchRepository $owed,
    ) {}

    public function purgeConnection(int $connectionId): Result
    {
        do {
            $credits = $this->people->deleteConnectionProviderCredits($connectionId, SettingsRegistry::METADATA_PROVIDER_CREDIT_CHUNK);
            if ($credits->isFailure()) {
                return $credits;
            }
        } while ($credits->getValue()['credits'] > 0);

        $passes = $this->passes->purgeConnection($connectionId);
        if ($passes->isFailure()) {
            return $passes;
        }
        $matches = $this->matches->purgeConnection($connectionId);
        if ($matches->isFailure()) {
            return $matches;
        }
        $misses = $this->conversionAbsences->purgeConnection($connectionId);
        if ($misses->isFailure()) {
            return $misses;
        }
        $owed = $this->owed->purgeConnection($connectionId);
        if ($owed->isFailure()) {
            return $owed;
        }
        $this->artworkCache->deleteKeysUnder(MetadataProviderImageKeys::ALL_PREFIXES);

        return $this->rows->purgeConnection($connectionId);
    }
}
