<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Config\Model\MediaKind;
use App\Core\Utils\Cast;

/**
 * The mark a column preset gives a column that holds a value only for one kind of file, so the
 * column stays out of a view whose files cannot have that value. A video column, such as
 * Resolution, shows only where a library in the view can hold video, and a music column, such as
 * Album, only where one can hold music, which spares a music library columns of dashes.
 *
 * The mark is part of the preset, so Default and the column presets Tabularr ships carry it and a
 * person's own preset shows its columns as it holds them. A hidden column is left out of the
 * table's columns and so of its widths and its sort, and it comes back as it is in a view that
 * can hold its kind.
 */
final class ColumnShowsFor
{
    /** The part of a column that holds the mark. */
    public const string KEY = 'shows_for';

    /** A column of a value only video files have, which a music library shows as dashes. */
    public const string VIDEO = 'video';

    /** A column of a value only music files have, which a movie or series library shows as dashes. */
    public const string MUSIC = 'music';

    private function __construct() {}

    /** The mark a column's part names, or null for none or one this version does not know. */
    public static function of(mixed $value): ?string
    {
        $mark = strtolower(trim(Cast::toString($value)));

        return in_array($mark, [self::VIDEO, self::MUSIC], true) ? $mark : null;
    }

    /**
     * The columns a view shows whose library paths are of these kinds. A path with no kind, an
     * Other path, can hold any file, and a view whose paths are not known shows every column.
     *
     * @template T of array<string, mixed>
     * @param array<int, T> $columns
     * @param list<MediaKind|null> $pathKinds The kind of each library path the view reads.
     * @return list<T>
     */
    public static function shown(array $columns, array $pathKinds): array
    {
        $holdsVideo = $pathKinds === [] || array_any($pathKinds, static fn(?MediaKind $kind): bool => $kind !== MediaKind::Music);
        $holdsMusic = $pathKinds === [] || array_any($pathKinds, static fn(?MediaKind $kind): bool => $kind === MediaKind::Music || $kind === null);

        return array_values(array_filter($columns, static fn(array $column): bool => match (self::of($column[self::KEY] ?? null)) {
            self::VIDEO => $holdsVideo,
            self::MUSIC => $holdsMusic,
            default     => true,
        }));
    }

    /** The mark the column presets Tabularr ships give a column, by its key. */
    public static function forShippedColumn(string $key): ?string
    {
        return match (true) {
            str_starts_with($key, 'video.'), str_starts_with($key, 'calc_video.') => self::VIDEO,
            str_starts_with($key, 'music.') => self::MUSIC,
            default => null,
        };
    }
}
