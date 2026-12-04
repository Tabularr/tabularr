<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\ValueCatalog;

/**
 * The host of a settings field that holds a list of extensions and `@group` names.
 *
 * `initTokenFieldsAuto()` builds a token field into it whose menu offers the extension
 * catalog. Its hidden input carries `$name` and posts the values joined by ", ", the shape the
 * settings save path and the stored defaults already use, so Reset compares like with like.
 */
final readonly class ExtensionListField
{
    /** How a value is rewritten as it becomes a token: lowercase, with a leading dot dropped. */
    public const array NORMALIZE = ['lowercase' => true, 'dropLeading' => '.'];

    /**
     * Renders the empty host with the page's `$class`. `$suggested` is what the row's Use
     * Default button fills in.
     */
    public static function html(string $id, string $class, string $name, string $value, string $label, ?string $suggested = null): string
    {
        $options = [
            'name'      => $name,
            'values'    => self::values($value),
            'catalog'   => ValueCatalog::Extension->value,
            'surface'   => 'settings',
            'label'     => $label,
            'normalize' => self::NORMALIZE,
            'separator' => ', ',
            'prefetch'  => true,
        ];
        $json = ViewEscape::jsonAttribute($options);
        $suggestedAttribute = $suggested === null ? '' : ' data-suggested-value="' . ViewEscape::escape($suggested) . '"';

        return '<div id="' . ViewEscape::escape($id) . '" class="' . ViewEscape::escape($class) . '" data-token-field="' . $json . '"'
            . $suggestedAttribute . '></div>';
    }

    /**
     * The stored comma string as a list, blanks dropped.
     *
     * @return list<string>
     */
    private static function values(string $value): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn(string $part): bool => $part !== ''));
    }
}
