<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/**
 * The fields the Default Sort Field setting offers, each named as the column picker names its
 * column, so the setting and the table never call one field by two names.
 */
final class DefaultSortFields
{
    /** The column keys offered, in the order the setting lists them. */
    private const array KEYS = ['file.file_path', 'file.file_size', 'file.filename', 'title.title', 'title.release_year', 'file.created_at'];

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        $columns = MediaColumnReferenceCatalog::columns();

        return array_map(static fn(string $key): array => ['value' => $key, 'label' => Cast::toString($columns[$key]['label'] ?? $key)], self::KEYS);
    }
}
