<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Tasks\Staging\WaitingRowsOrder;

/**
 * A column the Staged Files table sorts by. Date, newest first, is the table's default.
 *
 * A column's first click sorts it the way a reviewer reads it first: names from A, the
 * largest originals first, and the outputs that shrank the most first.
 */
enum StagedFilesSort: string
{
    case Date = 'date';
    case File = 'file';
    case Size = 'size';
    case Percent = 'percent';

    /** Whether the first click on this column sorts it descending. */
    public function descendsFirst(): bool
    {
        return match ($this) {
            self::Date, self::Size => true,
            self::File, self::Percent => false,
        };
    }

    /**
     * The order the rows are read in for this column: the date, the original's file name in
     * natural order, the original's size, and the output's size over the original's, where an
     * original of no size sorts after every ratio.
     */
    public function order(): WaitingRowsOrder
    {
        return match ($this) {
            self::Date    => WaitingRowsOrder::Date,
            self::File    => WaitingRowsOrder::File,
            self::Size    => WaitingRowsOrder::Size,
            self::Percent => WaitingRowsOrder::Percent,
        };
    }
}
