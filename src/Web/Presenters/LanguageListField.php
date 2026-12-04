<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\ValueCatalogs\CatalogEntry;

/**
 * The host of a settings field that holds a list of languages by their two-letter codes, such as
 * Languages to List in the New Subtitles section of the Scanning settings page.
 *
 * `initTokenFieldsAuto()` builds a token field into it whose menu offers the languages the
 * caller passes, which are the base languages of {@see \App\Web\ValueCatalogs\LanguageCatalog}
 * because a subtitle's name claims a language by its two-letter code and never a region, and
 * nothing typed that is not one of them becomes a token. Its hidden input carries `$name` and
 * posts the codes joined by commas, which is the shape the setting stores, so Reset compares
 * like with like.
 */
final readonly class LanguageListField
{
    /**
     * Renders the empty host with the page's `$class`.
     *
     * @param list<CatalogEntry> $languages
     */
    public static function html(string $id, string $class, string $name, string $value, string $label, array $languages): string
    {
        $options = [
            'name'        => $name,
            'values'      => self::values($value),
            'source'      => ['entries' => array_map(static fn(CatalogEntry $entry): array => $entry->toArray(), $languages), 'library' => null],
            'surface'     => 'settings',
            'label'       => $label,
            'placeholder' => 'Add a language…',
            'normalize'   => ['lowercase' => true],
            'separator'   => ',',
            'freeText'    => false,
        ];

        return '<div id="' . ViewEscape::escape($id) . '" class="' . ViewEscape::escape($class) . '" data-token-field="' . ViewEscape::jsonAttribute($options) . '"></div>';
    }

    /**
     * The stored codes as a list, lowercase, with blanks dropped.
     *
     * @return list<string>
     */
    private static function values(string $value): array
    {
        return array_values(array_filter(array_map(static fn(string $part): string => strtolower(trim($part)), explode(',', $value)), static fn(string $part): bool => $part !== ''));
    }
}
