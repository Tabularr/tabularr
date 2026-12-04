<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1\Search;

use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Api\V1\Search\ConditionCatalog;
use App\Web\Api\V1\Search\ConditionKey;
use PHPUnit\Framework\TestCase;
use Tests\Support\Json\JsonPointer;
use Tests\Support\Web\OpenApiDocument;

/**
 * The condition keys a search takes are a contract. `x-condition-keys` in `api/openapi.yaml`
 * lists each one, and the filter builder's catalog is what the search compiles, so the two
 * stay equal and a key changes only with the spec.
 */
final class ConditionKeysMatchTheSpecTest extends TestCase
{
    public function testTheSpecListsEveryPublishedKeyAsTheCatalogDeclaresIt(): void
    {
        $catalog = array_map(static function (ConditionKey $key): array {
            $entry = ['kind' => $key->kind, 'operators' => $key->operators];
            if ($key->choices !== []) {
                $entry['choices'] = $key->choices;
            }
            if ($key->perTrack) {
                $entry['perTrack'] = true;
            }
            if ($key->comparable) {
                $entry['compareTo'] = true;
            }
            return $entry;
        }, ConditionCatalog::published());

        $spec = JsonPointer::array(OpenApiDocument::read(), '/components/schemas/ConditionKey/x-condition-keys');

        self::assertSame(array_keys($catalog), array_keys($spec), 'A key was added to or removed from the filter builder. Change x-condition-keys in api/openapi.yaml with it.');
        self::assertSame($catalog, $spec);
    }

    public function testEveryBuilderFieldIsAPublishedOrARetiredKey(): void
    {
        $fields = 0;
        $hidden = [];
        foreach (MediaTableMetadata::filterBuilderCatalog() as $group) {
            foreach (is_array($group['fields'] ?? null) ? $group['fields'] : [] as $field) {
                self::assertIsArray($field);
                // A field with no operators is a column alone, such as Not Sent to Plex, which is
                // filled after the page is read, so no rule can name it and it is no key.
                if (($field['operators'] ?? null) === []) {
                    continue;
                }
                $fields++;
                if (($field['hidden'] ?? false) === true) {
                    $hidden[] = $field['key'];
                }
            }
        }

        $all = ConditionCatalog::all();
        self::assertCount($fields, $all, 'A builder field has a display type ConditionCatalog::KINDS does not map, so it is not published.');
        self::assertSame($hidden, array_keys(array_filter($all, static fn(ConditionKey $key): bool => $key->retired)));
    }
}
