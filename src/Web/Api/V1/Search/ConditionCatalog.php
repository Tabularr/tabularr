<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Search;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\LibraryRuleReferences;

/**
 * The condition keys a v1 search publishes, read from the filter builder's catalog.
 *
 * A key is the builder's `source.field`, so a saved filter preset and a search name a
 * condition the same way. The builders' hidden fields are retired keys: a preset that holds
 * one still runs, and a body that names one is refused. `api/openapi.yaml` lists every
 * published key under `x-condition-keys`, and `ConditionKeysMatchTheSpecTest` holds the two
 * equal, so a key changes only with the contract.
 */
final class ConditionCatalog
{
    /** The keys whose values are paths in this app's view. */
    public const array PATH_KEYS = ['file.file_path', 'title.title_path'];

    /** The operators that take no value. */
    public const array VALUELESS_OPERATORS = ['is_null', 'is_not_null', 'is_tagged', 'is_untagged'];

    /** The operators that compare against one value. */
    public const array SINGLE_VALUE_OPERATORS = ['gt', 'gte', 'lt', 'lte'];

    /** The operators a condition with `compareTo` takes. */
    public const array COMPARISON_OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'percent_above_gte', 'percent_below_gte', 'percent_difference_gt'];

    /** The operators that compare by a percentage, which `percent` carries. */
    public const array PERCENT_OPERATORS = ['percent_above_gte', 'percent_below_gte', 'percent_difference_gt'];

    /** The most values one condition takes. */
    public const int MAX_VALUES = 500;

    /** The most conditions one group takes. */
    public const int MAX_CONDITIONS = 64;

    /**
     * The value kind each of the catalog's display types publishes as. A type missing here
     * leaves its fields unpublished, which `ConditionKeysMatchTheSpecTest` reports.
     */
    private const array KINDS = [
        'text'           => 'text',
        'filename'       => 'text',
        'integer'        => 'integer',
        'decimal'        => 'number',
        'fps'            => 'number',
        'ratio'          => 'number',
        'bytes'          => 'bytes',
        'seconds'        => 'seconds',
        'bitrate'        => 'bits_per_second',
        'unix_timestamp' => 'timestamp',
        'boolean'        => 'boolean',
        'id_map'         => 'library_key',
        'name_map'       => 'name',
        'title_tag_set'  => 'tag_key',
        'presence'       => 'choice',
        'resolution'     => 'choice',
    ];

    /**
     * Every key, the retired ones included, in the catalog's order.
     *
     * @return array<string, ConditionKey>
     */
    public static function all(): array
    {
        $keys = [];
        foreach (MediaTableMetadata::filterBuilderCatalog() as $group) {
            $source = Cast::toString($group['group'] ?? '');
            $perTrack = ($group['multi_track'] ?? false) === true;
            $fields = is_array($group['fields'] ?? null) ? $group['fields'] : [];
            foreach ($fields as $meta) {
                if (!is_array($meta)) {
                    continue;
                }
                $kind = self::KINDS[Cast::toString($meta['type'] ?? '')] ?? null;
                if ($kind === null) {
                    continue;
                }
                // An id_map field names libraries, except the Library Folder field, which names a folder of one.
                if (($meta['lookup_type'] ?? null) === LibraryRuleReferences::FOLDER_LOOKUP) {
                    $kind = 'library_folder';
                }
                $field = Cast::toString($meta['field'] ?? '');
                $operators = array_values(array_unique(array_map(Cast::toString(...), is_array($meta['operators'] ?? null) ? $meta['operators'] : [])));
                if ($operators === []) {
                    continue;
                }
                $key = $source . '.' . $field;
                $keys[$key] = new ConditionKey(
                    $key,
                    $source,
                    $field,
                    $kind,
                    $operators,
                    $kind === 'choice' ? self::choices($meta['static_values'] ?? []) : [],
                    $perTrack,
                    isset($meta['comparison']),
                    ($meta['hidden'] ?? false) === true,
                );
            }
        }

        return $keys;
    }

    /**
     * The keys a body may name.
     *
     * @return array<string, ConditionKey>
     */
    public static function published(): array
    {
        return array_filter(self::all(), static fn(ConditionKey $key): bool => !$key->retired);
    }

    /**
     * A choice field's values, which a presence field keys by value and the resolution lists.
     *
     * @return list<string>
     */
    private static function choices(mixed $static): array
    {
        if (!is_array($static)) {
            return [];
        }

        return array_map(Cast::toString(...), array_is_list($static) ? $static : array_keys($static));
    }
}
