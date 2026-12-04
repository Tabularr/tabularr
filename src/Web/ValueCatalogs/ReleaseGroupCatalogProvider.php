<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\MediaManager\Repositories\MediaManagerReleaseGroupRepository;

/**
 * The release groups Sonarr and Radarr record for the library's files, which
 * Release Groups to Tag offers by name as a person types. Each is valued as Sonarr spells it, and its tag
 * form, such as `-ntb`, is an alias, so a search for either finds it. A failed read is logged and
 * offers nothing, and the field still takes a typed group.
 */
final class ReleaseGroupCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly MediaManagerReleaseGroupRepository $releaseGroups,
        private readonly ResultHandler $resultHandler,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::ReleaseGroup;
    }

    #[\Override]
    public function supplied(): array
    {
        $read = $this->releaseGroups->held()->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [];
        }

        return array_map(
            static fn(string $group): CatalogEntry => new CatalogEntry($group, $group, ['-' . strtolower($group)]),
            $read->getValue(),
        );
    }

    #[\Override]
    public function library(): ?Result
    {
        return null;
    }
}
