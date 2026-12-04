<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The page numbers a pager shows, with a gap marker where it skips a run.
 *
 * The first and last pages are always shown, and so are the current page and its neighbor
 * on each side. A gap that would hide a single page shows that page instead, because a gap
 * marker is as wide as the button it replaces.
 */
final readonly class PageWindow
{
    /** How many pages either side of the current one are shown. */
    public const int NEIGHBORS = 1;

    /**
     * @return list<int|null> Page numbers in order, with null standing for a gap.
     */
    public static function pages(int $page, int $totalPages): array
    {
        $totalPages = max(1, $totalPages);
        $page = min(max(1, $page), $totalPages);

        $shown = [1 => true, $totalPages => true];
        for ($candidate = $page - self::NEIGHBORS; $candidate <= $page + self::NEIGHBORS; $candidate++) {
            if ($candidate >= 1 && $candidate <= $totalPages) {
                $shown[$candidate] = true;
            }
        }
        ksort($shown);

        $pages = [];
        $previous = 0;
        foreach (array_keys($shown) as $number) {
            if ($number - $previous === 2) {
                $pages[] = $number - 1;
            } elseif ($number - $previous > 2) {
                $pages[] = null;
            }
            $pages[] = $number;
            $previous = $number;
        }

        return $pages;
    }
}
