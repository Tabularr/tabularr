<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\RowReference;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\Library\References\ReferenceDirectory;
use App\Library\TitleTags\TitleTagIntegrationService;

/**
 * The connections a title tag sync can cover, valued by their `connections.id`, which is
 * what Sync Title Tags stores. Every other connection here names a stored id and is not
 * offered. A failed read is logged and offers nothing.
 */
final class ConnectionCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly TitleTagIntegrationService $integrations,
        private readonly ReferenceDirectory         $references,
        private readonly ResultHandler              $resultHandler,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::Connection;
    }

    #[\Override]
    public function supplied(): array
    {
        $read = $this->integrations->listConnections()->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [];
        }

        $offered = array_map(
            static fn(array $row): CatalogEntry => new CatalogEntry(
                Cast::toString($row['id'] ?? ''),
                Cast::toString($row['name'] ?? ''),
                [Cast::toString($row['type'] ?? '')],
            ),
            $read->getValue(),
        );
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        $names = $index->isSuccess() ? $index->getValue()->names(RowReference::Connection) : [];
        foreach ($offered as $entry) {
            unset($names[(int) $entry->value]);
        }
        foreach ($names as $id => $name) {
            $offered[] = new CatalogEntry((string) $id, $name, isOffered: false);
        }

        return $offered;
    }

    #[\Override]
    public function library(): ?Result
    {
        return null;
    }
}
