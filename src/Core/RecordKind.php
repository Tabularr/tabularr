<?php

declare(strict_types=1);

namespace App\Core;

/**
 * What the ids of an option that holds rows only this installation has are ids of, so the Task
 * Monitor's Run info names each row rather than show its id, and an option that holds a JSON list
 * of such rows shows how many it holds. An option declares it under {@see KEY} beside its
 * {@see RowReference::Record}, which says the ids never travel.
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

    /** A copy a task kept in the trash, a `task_trash_copies` row, named by its file name in the trash. */
    case TrashCopy = 'trash_copy';

    /** A run of the matcher's calibration, named "Run #N" by its number. */
    case CalibrationRun = 'calibration_run';

    /**
     * The titles a run of the matcher's calibration covers: `sample`, `all`, or `path:N` for the
     * titles under library path N, named in words and a library path by its folder.
     */
    case CalibrationScope = 'calibration_scope';

    /**
     * The upgrades Sonarr, Radarr, or Lidarr made, a JSON list with one record for each file an
     * upgrade replaced, shown as how many files were replaced.
     */
    case Upgrades = 'upgrades';

    /** The rows checked on the Trash page, a JSON list of their keys, shown as how many rows. */
    case TrashRows = 'trash_rows';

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
