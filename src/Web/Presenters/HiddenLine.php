<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The hidden line, which says how many rows a list's filters hide and why, with Show All.
 *
 * `app/hidden-line` words it and shows it while a filter hides something, and it follows the
 * hidden line catalog entry in docs/STYLE_GUIDELINES.md. The view writes the Show All button
 * between `open()` and `close()`, so the guards that read view source find its `data-action`.
 */
final readonly class HiddenLine
{
    /**
     * The line's opening tag and its empty text. It is hidden until it has one.
     *
     * @param bool                       $strip      A padded row of its own rather than part of a bar.
     * @param bool                       $row        The end of a row of its own inside a bar.
     * @param array<string, string|true> $attributes The line's own attributes, such as a hook.
     */
    public static function open(bool $strip = false, bool $row = false, array $attributes = []): string
    {
        return '<div class="hidden-line' . ($strip ? ' hidden-line--strip' : '') . ($row ? ' hidden-line--row' : '') . '"' . self::attributes($attributes)
            . ' hidden><span role="status" data-hidden-text></span>';
    }

    /** The end of a line that `open()` started. */
    public static function close(): string
    {
        return '</div>';
    }

    /** @param array<string, string|true> $attributes */
    private static function attributes(array $attributes): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return $html;
    }
}
