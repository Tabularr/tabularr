<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Merge\MetadataSourceCounts;
use App\Library\Rename\FilenameTemplateTokenTable;
use App\Library\Rename\TemplateFieldValueSource;
use App\MediaTable\Fields\FieldValueNames;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MetadataProvider\Support\MetadataProviderDetailFields;
use App\Web\Query\MediaTableQueryBuilder;

/**
 * Reads filename-template field values through the media column catalog.
 *
 * A token prints what the table cell shows, so a stored code prints its name, such as Talk Show
 * for a series type, and a JSON list of names prints the names joined by commas, because a file
 * name holds neither a code's number nor JSON.
 */
final class CatalogTemplateFieldValueSource implements TemplateFieldValueSource
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaTableQueryBuilder $queryBuilder,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * Reads `$fieldKeys`, or every field a template may name when it is null. A field a template
     * may not name, such as a path, is never read.
     *
     * @param list<int> $mediaFileIds
     * @param list<string>|null $fieldKeys
     * @return Result<array<int, array<string, bool|float|int|string|null>>>
     */
    #[\Override]
    public function load(array $mediaFileIds, ?array $fieldKeys = null): Result
    {
        $keys = self::enabledFieldKeys();
        if ($fieldKeys !== null) {
            $keys = array_values(array_intersect($keys, $fieldKeys));
        }
        if ($mediaFileIds === [] || $keys === []) {
            return Result::successWithArray([], 'No template field values.', LogLevel::Debug);
        }

        $columns = MediaColumnReferenceCatalog::columns();
        $valuesByFile = [];
        foreach (array_chunk(array_values(array_unique($mediaFileIds)), 100) as $ids) {
            $query = $this->queryBuilder->buildTemplateFieldValuesQuery($ids, $keys);
            $rows = $this->runner->fetchAll(
                $query->sql,
                $query->bindings,
                'Catalog template field values',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $fileId = RowCast::int($row['media_file_id'] ?? null);
                $values = [];
                foreach ($keys as $key) {
                    $rowKey = Cast::toString($columns[$key]['row_key'] ?? '');
                    if ($rowKey === '' || !array_key_exists($rowKey, $row)) {
                        continue;
                    }
                    $value = $row[$rowKey];
                    $values[$key] = is_bool($value) || is_float($value) || is_int($value)
                        || is_string($value) || $value === null
                        ? self::shown($key, $columns[$key], $value)
                        : null;
                }
                $valuesByFile[$fileId] = $values;
            }
        }

        return Result::successWithArray(
            $valuesByFile,
            'Loaded template field values for ' . count($valuesByFile) . ' files.',
            LogLevel::Debug,
        );
    }

    /**
     * The value a token prints for `$key`: a list's names joined by commas, a code's name, or the
     * value as stored. A list that does not decode prints as stored, so nothing is lost. A list of
     * a provider's Details joins its names by commas too, and items that hold commas of their own,
     * as a release and an award do, by semicolons.
     *
     * @param array<string, mixed> $column
     */
    private static function shown(string $key, array $column, bool|float|int|string|null $value): bool|float|int|string|null
    {
        if ($value === null || is_bool($value)) {
            return $value;
        }
        if (MediaColumnReferenceCatalog::holdsJsonNameList(Cast::toString($column['group'] ?? ''), Cast::toString($column['field'] ?? ''))) {
            $error = null;
            $names = Json::decodeValue((string) $value, $error);

            return $error === null && is_array($names) ? implode(', ', Cast::toTrimmedNonEmptyStringList($names)) : $value;
        }
        // An object whose keys are codes, such as the sources of a title's details, prints each code's name,
        // with a media manager's upstream after it as the column shows it.
        if (MediaColumnReferenceCatalog::holdsJsonNameKeys(Cast::toString($column['group'] ?? ''), Cast::toString($column['field'] ?? ''))) {
            $error = null;
            $codes = Json::decodeValue((string) $value, $error);

            return $error === null && is_array($codes)
                ? implode(', ', array_map(static fn(string $code): string => FieldValueNames::nameOf($key, $code), MetadataSourceCounts::shownKeys(array_map(strval(...), array_keys($codes)))))
                : $value;
        }
        $group = Cast::toString($column['group'] ?? '');
        $field = Cast::toString($column['field'] ?? '');
        if (MetadataProviderDetailFields::isListField($group, $field)) {
            // The cell's separator has characters a file name cannot hold, which cleaning would turn into spaces.
            return implode(
                MetadataProviderDetailFields::itemsAreNames($field) ? ', ' : '; ',
                explode(MetadataProviderDetailFields::SEPARATOR, (string) $value),
            );
        }
        $text = (string) $value;
        $name = FieldValueNames::nameOf($key, $text);

        return $name === $text ? $value : $name;
    }

    /** @return list<string> */
    public static function enabledFieldKeys(): array
    {
        $keys = [];
        foreach (MediaColumnReferenceCatalog::groupedBuilderOptions() as $group) {
            $options = is_array($group['options'] ?? null) ? $group['options'] : [];
            foreach ($options as $option) {
                if (!is_array($option)) {
                    continue;
                }
                $key = Cast::toString($option['column_key'] ?? '');
                if ($key !== '' && !FilenameTemplateTokenTable::isBlockedField($key)) {
                    $keys[] = $key;
                }
            }
        }

        return $keys;
    }
}
