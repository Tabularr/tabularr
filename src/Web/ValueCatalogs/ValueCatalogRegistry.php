<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\RowReference;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;

/**
 * Maps each {@see ValueCatalog} case to its provider and builds the payload the endpoint
 * serves.
 *
 * The library half keeps only values the supplied list holds, spelled as the supplied list
 * spells them, because the supplied list defines what a field offers. A failed library read
 * is logged and served as an empty list, so the menu keeps its two groups. A catalog whose
 * values no person reads carries `hideValues`, and one of row ids `gone`, the name of a value
 * whose row was removed.
 *
 * @phpstan-type CatalogPayload array{entries: list<array{value: string, label: string, aliases: list<string>, members?: list<string>, detail?: string, offered?: false}>, library: list<string>|null, hideValues?: true, gone?: string}
 */
final class ValueCatalogRegistry
{
    /** @var array<string, ValueCatalogProvider> */
    private readonly array $providers;

    /** @param list<ValueCatalogProvider> $providers */
    public function __construct(
        array $providers,
        private readonly ResultHandler $resultHandler,
    ) {
        $byCatalog = [];
        foreach ($providers as $provider) {
            $byCatalog[$provider->catalog()->value] = $provider;
        }
        $this->providers = $byCatalog;
    }

    /** The provider of a catalog, or null when none is registered. */
    public function provider(ValueCatalog $catalog): ?ValueCatalogProvider
    {
        return $this->providers[$catalog->value] ?? null;
    }

    /**
     * The entries and library values of one catalog, or null when it has no provider.
     *
     * @return CatalogPayload|null
     */
    public function payload(ValueCatalog $catalog): ?array
    {
        $provider = $this->provider($catalog);
        if ($provider === null) {
            return null;
        }

        $supplied = $provider->supplied();
        $entries = array_map(static fn(CatalogEntry $entry): array => $entry->toArray(), $supplied);
        $payload = ['entries' => $entries, 'library' => $this->library($provider, $supplied)];
        if ($catalog->hidesValues()) {
            $payload['hideValues'] = true;
        }
        if ($catalog->holdsRowIds()) {
            $payload['gone'] = RowReference::from($catalog->value)->goneLabel();
        }

        return $payload;
    }

    /**
     * @param list<CatalogEntry> $supplied
     * @return list<string>|null
     */
    private function library(ValueCatalogProvider $provider, array $supplied): ?array
    {
        $read = $provider->library();
        if ($read === null) {
            return null;
        }
        $read->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [];
        }

        $byLower = [];
        foreach ($supplied as $entry) {
            $byLower[strtolower($entry->value)] ??= $entry->value;
        }
        $values = [];
        foreach ($read->getValue() as $value) {
            $known = $byLower[strtolower(trim($value))] ?? null;
            if ($known !== null) {
                $values[$known] = $known;
            }
        }

        return array_values($values);
    }
}
