<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * The sortable head cell of a data table, and the width a head cell reserves.
 *
 * Every sortable head a view draws comes from here, and `app/data-table` keeps the ones a
 * script sorts in step. Both follow the data table catalog entry in docs/STYLE_GUIDELINES.md.
 */
final readonly class DataTable
{
    /**
     * One `th` holding the sort button. The arrow is written only when `$changed` says the
     * rows are out of their default order, and `aria-sort` says the order either way.
     *
     * An attribute whose value is `true` is written bare.
     *
     * @param string                     $label            The column's name, as text.
     * @param 'asc'|'desc'|null          $direction        The rows' order when this column sorts them, else null.
     * @param bool                       $changed          Whether the user sorted the rows out of their default order.
     * @param string                     $class            The cell's classes, such as `data-table__num`.
     * @param array<string, string|true> $attributes       The button's attributes, such as its `hx-get`.
     * @param array<string, string|true> $cellAttributes   The cell's own attributes.
     * @param 'asc'|'desc'|null          $defaultDirection The order this column gives by default, for a table a script sorts.
     */
    public static function sortHead(
        string $label,
        ?string $direction,
        bool $changed = false,
        string $class = '',
        array $attributes = [],
        array $cellAttributes = [],
        ?string $defaultDirection = null,
    ): string {
        $ariaSort = match ($direction) {
            'asc' => 'ascending',
            'desc' => 'descending',
            default => 'none',
        };
        $icon = match ($direction !== null && $changed ? $direction : null) {
            'asc' => Icon::ColumnSortAsc->html('data-table__sort-icon'),
            'desc' => Icon::ColumnSortDesc->html('data-table__sort-icon'),
            default => '',
        };
        $cell = ($class === '' ? [] : ['class' => $class])
            + ['aria-sort' => $ariaSort]
            + ($defaultDirection === null ? [] : ['data-sort-default' => $defaultDirection])
            + $cellAttributes;
        $button = ['type' => 'button', 'class' => 'data-table__sort' . ($direction !== null && $changed ? ' is-sorted' : '')]
            + $attributes;

        return '<th' . self::attributes($cell) . '><button' . self::attributes($button) . '>'
            . ViewEscape::escape($label) . $icon . '</button></th>';
    }

    /**
     * The widest texts a column can show, drawn in a head cell after its name but never seen,
     * so the column is as wide as the widest of them on every page, whatever the rows of one
     * page hold. Each text is escaped and drawn on a line of its own.
     *
     * @param list<string> $texts
     */
    public static function reserve(array $texts): string
    {
        return self::reserveLines(array_map(ViewEscape::escape(...), $texts));
    }

    /**
     * The widest badges a column can show, reserved in its head as reserve() reserves texts,
     * for a column whose values are badges, which are wider than their words.
     *
     * @param array<string, BadgeTone> $badges Each label with the tone it is drawn in.
     */
    public static function reserveBadges(array $badges): string
    {
        $lines = [];
        foreach ($badges as $label => $tone) {
            $lines[] = Badge::html((string) $label, $tone);
        }

        return self::reserveLines($lines);
    }

    /** @param list<string> $linesHtml Lines the caller escaped. */
    private static function reserveLines(array $linesHtml): string
    {
        return '<span class="data-table__reserve" aria-hidden="true"><span>' . implode('</span><span>', $linesHtml) . '</span></span>';
    }

    /**
     * @param array<string, string|true> $attributes
     */
    private static function attributes(array $attributes): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return $html;
    }
}
