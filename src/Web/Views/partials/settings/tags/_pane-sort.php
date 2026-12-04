<?php

declare(strict_types=1);

use App\Web\Presenters\DataTable;

/**
 * The sortable column header of a Title Tags pane, as `$sortHeader`.
 *
 * A header is a button that loads the pane sorted by its column on the first page. Clicking
 * the sorted column reverses it, and another column starts in the direction it reads best
 * in, such as a name A to Z and a count largest first. The pane includes this file with
 * `$query`, the pane's state as its links carry it, `$activeSort` and `$activeDir`, the sort
 * its rows are in, and `$sortChanged`, whether that sort is other than the view's default.
 *
 * @param array<string, string> $query
 * @param string $activeSort
 * @param string $activeDir `asc` or `desc`
 * @param bool $sortChanged
 */

/** @var array<string, string> $query */
$sortQuery = is_array($query ?? null) ? $query : [];
$sortColumn = is_string($activeSort ?? null) ? $activeSort : '';
$sortDirection = ($activeDir ?? '') === 'asc' ? 'asc' : 'desc';
$sortIsChanged = ($sortChanged ?? false) === true;

/**
 * One `th` with its button: the label, the column the server sorts by, and its first
 * direction. The label is literal text from the pane body.
 */
$sortHeader = static function (string $label, string $column, string $firstDir, string $class = '') use ($sortQuery, $sortColumn, $sortDirection, $sortIsChanged): string {
    $sorted = $column === $sortColumn;
    $next = $sorted ? ($sortDirection === 'asc' ? 'desc' : 'asc') : $firstDir;
    $target = array_diff_key($sortQuery, ['page' => true]);
    $target['sort'] = $column;
    $target['dir'] = $next;
    $url = '/partials/tags/view?' . http_build_query($target, '', '&', PHP_QUERY_RFC3986);

    return DataTable::sortHead(
        $label,
        $sorted ? $sortDirection : null,
        $sortIsChanged,
        trim($class . ' data-table__stack-head'),
        ['hx-get' => $url, 'hx-target' => '#ttag-pane', 'hx-swap' => 'outerHTML'],
    );
};
