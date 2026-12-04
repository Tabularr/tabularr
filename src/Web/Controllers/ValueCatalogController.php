<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\ValueCatalog;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\ValueCatalogs\ValueCatalogRegistry;

/**
 * Serves value catalogs to the chip fields that suggest from them.
 *
 * One request names every catalog a form shows, so the Run Task modal fetches all of its
 * menus at once. The body is `{catalogs: {<id>: {entries, library}}}`, and an id that names
 * no catalog refuses the whole request.
 */
final class ValueCatalogController
{
    public function __construct(
        private readonly ValueCatalogRegistry $registry,
        private readonly LoggerInterface      $logger,
    ) {}

    /** GET /ui/value-catalogs?ids=subtitle-language,subtitle-format */
    public function catalogs(Request $request): Response
    {
        $raw = $request->getStringQuery('ids');
        $ids = array_values(array_unique(array_filter(
            array_map(trim(...), explode(',', $raw)),
            static fn(string $id): bool => $id !== '',
        )));
        if ($ids === []) {
            $this->logger->notice('Value catalog request named no catalog.', LogCategory::forClass(self::class));
            return ApiResponder::error('Name at least one catalog in ids.', 422, 'no_catalog');
        }

        $catalogs = [];
        $unknown = [];
        foreach ($ids as $id) {
            $catalog = ValueCatalog::tryFrom($id);
            if ($catalog === null) {
                $unknown[] = $id;
                continue;
            }
            $catalogs[] = $catalog;
        }
        if ($unknown !== []) {
            $this->logger->notice('Value catalog request named unknown ids: ' . implode(', ', $unknown) . '.', LogCategory::forClass(self::class));
            return ApiResponder::error('No catalog is named ' . implode(', ', $unknown) . '.', 422, 'unknown_catalog', ['ids' => $unknown]);
        }

        $payloads = [];
        foreach ($catalogs as $catalog) {
            $payload = $this->registry->payload($catalog);
            if ($payload === null) {
                $this->logger->error('Value catalog ' . $catalog->value . ' has no provider.', LogCategory::forClass(self::class));
                return ApiResponder::error('The catalog ' . $catalog->value . ' could not be read.', 500, 'catalog_unavailable');
            }
            $payloads[$catalog->value] = $payload;
        }

        return Response::json(['catalogs' => $payloads]);
    }
}
