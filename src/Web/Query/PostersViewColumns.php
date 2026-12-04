<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\Cast;

/**
 * The columns the Posters view always shows, in a fixed order and under fixed names, before the
 * columns of the column preset chosen for the view.
 *
 * A preset column shows once. One whose title value is a fixed column's, such as File Size, whose
 * value of a title is its total size, shows only in the fixed place. The columns belong to the
 * view, not to what it draws for a title, so a change of the cards leaves them alone.
 */
final class PostersViewColumns
{
    /** The fixed columns in order, each with the name its header shows. */
    public const array FIXED = [
        TitleColumnValues::TITLE_COLUMN => 'Title',
        'title.release_year'            => 'Year',
        'title.added_at'                => 'Date Added',
        'calc_title.file_count'         => 'File Count',
        'calc_title.total_file_size'    => 'Total Size',
    ];

    /** Whether a column is one of the fixed columns. */
    public static function isFixed(string $columnKey): bool
    {
        return isset(self::FIXED[$columnKey]);
    }

    /**
     * The view's columns: the fixed ones, then the preset's that are none of them. A fixed column
     * takes the sort the preset gives the column that stands for it.
     *
     * @param list<array<string, mixed>> $presetColumns the preset's shown columns, in order
     * @return list<array<string, mixed>>
     */
    public static function compose(array $presetColumns): array
    {
        $fixed = [];
        foreach (self::FIXED as $key => $name) {
            $fixed[$key] = ['key' => $key, 'label' => $name, 'fixed' => true];
        }
        $others = [];
        $seen = [];
        foreach ($presetColumns as $column) {
            $key = Cast::toString($column['key'] ?? '');
            $shownAs = TitleColumnValues::titleColumnOf($key);
            if (isset($fixed[$shownAs])) {
                $sort = Cast::toString($column['sort'] ?? '');
                if (!isset($fixed[$shownAs]['sort']) && ($sort === 'asc' || $sort === 'desc')) {
                    $fixed[$shownAs]['sort'] = $sort;
                }
                continue;
            }
            if ($key !== '' && !isset($seen[$key])) {
                $seen[$key] = true;
                $others[] = $column;
            }
        }

        return [...array_values($fixed), ...$others];
    }
}
