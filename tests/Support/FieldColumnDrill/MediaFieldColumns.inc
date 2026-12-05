<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use Tests\Support\FieldColumnDrill\FieldColumnDrill;

// The real map loads under another name, so a field the drill leaves alone still reads the
// column the current schema gives it.
eval(str_replace(
    ['<?php', 'final class MediaFieldColumns'],
    ['', 'final class LiveMediaFieldColumns'],
    (string) file_get_contents(dirname(__DIR__, 3) . '/src/MediaTable/Fields/MediaFieldColumns.php'),
));

/**
 * The drill's stand-in for the real `MediaFieldColumns`, defined before the autoloader can
 * load the real one. It maps every drilled field to its renamed column.
 *
 * The file ends in `.inc` so that PHPStan and Composer, which read `.php` files, never see
 * a second declaration of the class.
 */
final class MediaFieldColumns
{
    /** The column of `$table` that holds `$field`, as the drill renamed it. */
    public static function column(string $table, string $field): string
    {
        return FieldColumnDrill::COLUMNS[$table][$field] ?? LiveMediaFieldColumns::column($table, $field);
    }

    /** The value of `$field` on the `$alias` row, read through the drill's column. */
    public static function valueSql(string $table, string $field, string $alias): string
    {
        return isset(FieldColumnDrill::COLUMNS[$table][$field])
            ? $alias . '.' . FieldColumnDrill::COLUMNS[$table][$field]
            : LiveMediaFieldColumns::valueSql($table, $field, $alias);
    }

    /** Whether `$field` holds a JSON list of names. A rename leaves the answer as it is. */
    public static function holdsJsonNameList(string $table, string $field): bool
    {
        return LiveMediaFieldColumns::holdsJsonNameList($table, $field);
    }

    /** Whether `$field` holds a JSON object keyed by names. A rename leaves the answer as it is. */
    public static function holdsJsonNameKeys(string $table, string $field): bool
    {
        return LiveMediaFieldColumns::holdsJsonNameKeys($table, $field);
    }

    /** Whether `$field` holds a JSON list of ids. A rename leaves the answer as it is. */
    public static function holdsJsonIdList(string $table, string $field): bool
    {
        return LiveMediaFieldColumns::holdsJsonIdList($table, $field);
    }

    /** Whether `$field` holds a JSON document. A rename leaves the answer as it is. */
    public static function holdsJsonDocument(string $table, string $field): bool
    {
        return LiveMediaFieldColumns::holdsJsonDocument($table, $field);
    }
}
