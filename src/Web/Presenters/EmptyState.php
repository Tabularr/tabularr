<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * The empty state, what a list, a panel or a page shows in place of content it does not have
 * yet, or while that content loads.
 *
 * Every empty state a view draws comes from here, so every one has the same anatomy and
 * sizes. `app/empty-state` is the twin for the ones a script builds, and both follow the
 * empty state catalog entry in docs/STYLE_GUIDELINES.md. An empty state whose content is
 * markup, such as a button or a link, opens with `open()`, and the view writes the content and
 * then `close()`, so the guards that read view source still find its `data-action`.
 */
final readonly class EmptyState
{
    /**
     * A boxed empty section, or a whole empty panel. An attribute whose value is `true` is
     * written bare.
     *
     * @param string                     $title      The line that says what is missing.
     * @param string                     $hint       The line under it that says what to do.
     * @param Icon|null                  $icon       The icon over the title.
     * @param bool                       $large      The whole-panel size.
     * @param bool                       $plain      No box.
     * @param bool                       $error      The tone of content that failed to load.
     * @param array<string, string|true> $attributes The box's own attributes, such as an id.
     * @param string                     $extra      Further classes on the box, such as a hook.
     */
    public static function html(
        string $title,
        string $hint = '',
        ?Icon $icon = null,
        bool $large = false,
        bool $plain = false,
        bool $error = false,
        array $attributes = [],
        string $extra = '',
    ): string {
        return self::open(large: $large, plain: $plain, error: $error, attributes: $attributes, extra: $extra)
            . ($icon === null ? '' : $icon->html('empty-state__icon'))
            . self::text($title, $hint)
            . '</div>';
    }

    /**
     * The heading and the line under it, as one group. The box spaces its groups apart by one
     * gap, and the line keeps only its own small space under the heading it explains.
     *
     * @param string $title The line that says what is missing.
     * @param string $hint  The line under it that says what to do.
     * @param bool   $busy  The heading of a busy panel, with the large spinner beside it.
     */
    public static function text(string $title, string $hint = '', bool $busy = false): string
    {
        return self::textOpen()
            . ($busy ? self::busyTitle($title) : '<p class="empty-state__title">' . ViewEscape::escape($title) . '</p>')
            . ($hint === '' ? '' : '<p class="empty-state__hint">' . ViewEscape::escape($hint) . '</p>')
            . self::textClose();
    }

    /**
     * The start of the heading's group, for a view whose heading or line holds markup, up to
     * `textClose()`.
     */
    public static function textOpen(): string
    {
        return '<div class="empty-state__text">';
    }

    /** The end of the group `textOpen()` started. */
    public static function textClose(): string
    {
        return '</div>';
    }

    /**
     * One line where a list would be, with an optional icon before it.
     *
     * @param string                     $text       The line, whose marked names it draws as names.
     * @param Icon|null                  $icon       The icon before the line.
     * @param bool                       $error      The tone of content that failed to load.
     * @param bool                       $fill       Fill the free space of a flex parent.
     * @param array<string, string|true> $attributes The line's own attributes, such as an id.
     * @param string                     $extra      Further classes on the line, such as a hook.
     */
    public static function line(
        string $text,
        ?Icon $icon = null,
        bool $error = false,
        bool $fill = false,
        array $attributes = [],
        string $extra = '',
    ): string {
        return self::open(small: true, error: $error, fill: $fill, attributes: $attributes, extra: $extra)
            . ($icon === null ? '' : $icon->html('empty-state__icon'))
            . '<span>' . OptionName::marked($text) . '</span></div>';
    }

    /**
     * The loading state, a spinner and the line that says what is loading, announced as a
     * status.
     *
     * @param string                     $text       What is loading, as "Loading media details…".
     * @param bool                       $fill       Fill the free space of a flex parent.
     * @param array<string, string|true> $attributes The line's own attributes, such as an id.
     * @param string                     $extra      Further classes on the line, such as a hook.
     */
    public static function loading(string $text = 'Loading…', bool $fill = false, array $attributes = [], string $extra = ''): string
    {
        return self::open(small: true, fill: $fill, attributes: ['role' => 'status'] + $attributes, extra: $extra)
            . Spinner::html()
            . '<span>' . ViewEscape::escape($text) . '</span></div>';
    }

    /**
     * The title of a whole panel that is busy, the logo's grid with the line beside it.
     *
     * @param string $title What is happening, as "Finding files".
     */
    public static function busyTitle(string $title): string
    {
        return '<span class="empty-state__busy">' . Spinner::html(large: true)
            . '<span class="empty-state__title">' . ViewEscape::escape($title) . '</span></span>';
    }

    /**
     * The start of an empty state whose content the view writes, up to `close()`.
     *
     * @param bool                       $small      One line where a list would be.
     * @param bool                       $large      The whole-panel size.
     * @param bool                       $plain      No box.
     * @param bool                       $error      The tone of content that failed to load.
     * @param bool                       $fill       Fill the free space of a flex parent.
     * @param array<string, string|true> $attributes The element's own attributes, such as an id.
     * @param string                     $extra      Further classes on the element, such as a hook.
     * @param 'div'|'p'                  $tag        The element, `p` for a line of text alone.
     */
    public static function open(
        bool $small = false,
        bool $large = false,
        bool $plain = false,
        bool $error = false,
        bool $fill = false,
        array $attributes = [],
        string $extra = '',
        string $tag = 'div',
    ): string {
        $classes = 'empty-state'
            . ($small ? ' empty-state--sm' : '')
            . ($large ? ' empty-state--lg' : '')
            . ($plain ? ' empty-state--plain' : '')
            . ($error ? ' empty-state--error' : '')
            . ($fill ? ' empty-state--fill' : '')
            . ($extra === '' ? '' : ' ' . $extra);

        return '<' . ViewEscape::escape($tag) . ' class="' . ViewEscape::escape($classes) . '"' . self::attributes($attributes) . '>';
    }

    /**
     * The end of an empty state `open()` started.
     *
     * @param 'div'|'p' $tag The element `open()` was given.
     */
    public static function close(string $tag = 'div'): string
    {
        return '</' . ViewEscape::escape($tag) . '>';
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
