<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\RowReference;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\Library\References\ReferenceDirectory;

/**
 * The libraries here, valued by their `libraries.id`, which is what a task's library option
 * stores. A failed read is logged and offers nothing.
 */
final class LibraryCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly ReferenceDirectory $references,
        private readonly ResultHandler      $resultHandler,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::Library;
    }

    #[\Override]
    public function supplied(): array
    {
        $index = $this->references->index()->log($this->resultHandler, __METHOD__);
        $names = $index->isSuccess() ? $index->getValue()->names(RowReference::Library) : [];

        return array_map(
            static fn(int $id, string $name): CatalogEntry => new CatalogEntry((string) $id, $name),
            array_keys($names),
            array_values($names),
        );
    }

    #[\Override]
    public function library(): ?Result
    {
        return null;
    }
}
