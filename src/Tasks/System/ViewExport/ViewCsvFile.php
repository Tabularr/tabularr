<?php

declare(strict_types=1);

namespace App\Tasks\System\ViewExport;

use App\Config\AppDataRoot;

/**
 * Where an Export Table View as CSV run saves its file. The name carries the run's id, so the Task
 * Monitor and the download find the file of a run without storing its path.
 */
final class ViewCsvFile
{
    /** The file's name, which the download offers too. */
    public static function name(int $jobId): string
    {
        return 'media-table-' . $jobId . '.csv';
    }

    /** The file's path under the data root's exports folder. */
    public static function path(int $jobId): string
    {
        return AppDataRoot::exportsDir() . '/' . self::name($jobId);
    }
}
