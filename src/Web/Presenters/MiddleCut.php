<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\RightToLeft;

/**
 * A name on one line that is cut in the middle where it does not fit, so its end, such as a
 * release group or `.en.sdh.srt`, always shows. `data-table.css` draws it, and the element around
 * it carries the whole name as its `title`.
 */
final class MiddleCut
{
    /** How much of the end is kept whole, in characters a reader sees. */
    private const int TAIL_LENGTH = 24;

    /**
     * The head and the tail of the name, which read as the one name, after the words that stand
     * before it, such as "Copy of ". A right-to-left name cut in two would show its parts in the
     * wrong order, so it stays whole, isolated by {@see ViewEscape::name()} in the part that
     * shortens with an ellipsis, and the words before it stand outside its isolate.
     */
    public static function html(string $name, string $before = ''): string
    {
        if (RightToLeft::in($name)) {
            return '<span class="data-table__cut"><span class="data-table__cut-head">' . ViewEscape::escape($before) . ViewEscape::name($name) . '</span></span>';
        }
        $name = $before . $name;
        if (preg_match('/^(.+?)(\X{' . self::TAIL_LENGTH . '})$/us', $name, $parts) !== 1) {
            return '<span class="data-table__cut"><span class="data-table__cut-tail">' . ViewEscape::escape($name) . '</span></span>';
        }

        return '<span class="data-table__cut"><span class="data-table__cut-head">' . ViewEscape::escape($parts[1]) . '</span>'
            . '<span class="data-table__cut-tail">' . ViewEscape::escape($parts[2]) . '</span></span>';
    }
}
