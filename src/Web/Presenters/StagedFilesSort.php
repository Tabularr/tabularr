<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\PathNormalizer;
use App\Tasks\Staging\StagedOutput;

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

    /** Orders two rows ascending by this column. */
    public function compare(StagedOutput $a, StagedOutput $b): int
    {
        return match ($this) {
            self::Date    => $a->stagedAt <=> $b->stagedAt,
            self::File    => strnatcasecmp(self::name($a), self::name($b)),
            self::Size    => $a->replacedBytes() <=> $b->replacedBytes(),
            self::Percent => self::ratio($a) <=> self::ratio($b),
        };
    }

    private static function name(StagedOutput $row): string
    {
        return basename(PathNormalizer::toUnix($row->sourcePath));
    }

    /** The output's size over the original's. An original of no size sorts after every ratio. */
    private static function ratio(StagedOutput $row): float
    {
        return $row->replacedBytes() > 0 ? $row->bytes / $row->replacedBytes() : INF;
    }
}
