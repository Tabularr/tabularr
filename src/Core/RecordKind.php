<?php

declare(strict_types=1);

namespace App\Core;

/**
 * What the ids of an option that holds rows only this installation has are ids of, so the Task
 * Monitor's Run info names each row rather than show its id. An option declares it under
 * {@see KEY} beside its {@see RowReference::Record}, which says the ids never travel.
 */
enum RecordKind: string
{
    /** A series, movie, or album, a `media_titles` row, named by its title. */
    case Title = 'title';

    /**
     * A series with the episode order it is to follow, held as `<title id>=<order>`, as the Set
     * Episode Order dialog writes it, named by the series title and the order's name.
     */
    case SeriesOrder = 'series_order';

    /** A file, a `media_files` row, named by its file name. */
    case MediaFile = 'media_file';

    /** The key of an option's declaration that holds the kind. */
    public const string KEY = 'record_kind';

    /**
     * The kind an option declares, or null for one that declares none.
     *
     * @param array<mixed> $field
     */
    public static function ofField(array $field): ?self
    {
        $declared = $field[self::KEY] ?? null;

        return $declared instanceof self ? $declared : null;
    }
}
