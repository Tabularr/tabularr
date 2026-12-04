<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * A name on one line that is cut in the middle where it does not fit, so its end, such as a
 * release group or `.en.sdh.srt`, always shows. `data-table.css` draws it, and the element around
 * it carries the whole name as its `title`.
 */
final class MiddleCut
{
    /** How much of the end is kept whole, in characters a reader sees. */
    private const int TAIL_LENGTH = 24;

    /** The head and the tail of the name, which read as the one name. */
    public static function html(string $name): string
    {
        if (preg_match('/^(.+?)(\X{' . self::TAIL_LENGTH . '})$/us', $name, $parts) !== 1) {
            return '<span class="data-table__cut"><span class="data-table__cut-tail">' . ViewEscape::escape($name) . '</span></span>';
        }

        return '<span class="data-table__cut"><span class="data-table__cut-head">' . ViewEscape::escape($parts[1]) . '</span>'
            . '<span class="data-table__cut-tail">' . ViewEscape::escape($parts[2]) . '</span></span>';
    }
}
