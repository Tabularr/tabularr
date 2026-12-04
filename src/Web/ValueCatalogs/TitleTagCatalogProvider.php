<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\TitleTagRepository;

/**
 * The title tags that can be assigned, valued by their stable key, which is what the title
 * tag options store. A failed read is logged and offers nothing.
 */
final class TitleTagCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly TitleTagRepository $tags,
        private readonly ResultHandler      $resultHandler,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::TitleTag;
    }

    #[\Override]
    public function supplied(): array
    {
        $read = $this->tags->listAssignable()->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [];
        }

        return array_map(
            static fn(TitleTag $tag): CatalogEntry => new CatalogEntry($tag->tagKey, $tag->label),
            $read->getValue(),
        );
    }

    #[\Override]
    public function library(): ?Result
    {
        return null;
    }
}
