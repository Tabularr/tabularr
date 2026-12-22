<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * The status line, the tone's icon and one message that says how an action went.
 *
 * Every status line a view or a controller draws comes from here, and `app/inline-status` is
 * the twin for the ones a script builds. Both follow the inline status catalog entry in
 * docs/STYLE_GUIDELINES.md. A holder a script fills later is a line with an empty message.
 */
final readonly class InlineStatus
{
    /**
     * One status line. An empty message draws an empty line, which takes no room until a
     * script fills it. An attribute whose value is `true` is written bare.
     *
     * @param string                     $message    The message, as text, whose marked names are drawn as names.
     * @param StatusTone                 $tone       The color and the icon the line leads with.
     * @param bool                       $small      The caption size.
     * @param bool                       $fade       Fade the line once it has been read.
     * @param Icon|null                  $icon       An icon in place of the tone's own.
     * @param array<string, string|true> $attributes The line's own attributes, such as a role.
     * @param string                     $extra      Further classes on the line, such as a hook.
     * @param 'div'|'span'|'p'           $tag        The element, `span` or `p` inside a line of text.
     * @param bool                       $twoLines   At most two lines of the message, for a row among
     *                                               many whose tooltip holds the whole text.
     * @param bool                       $busy       Whether the line says work that goes on, which the app's turning busy icon leads.
     */
    public static function html(
        string $message,
        StatusTone $tone = StatusTone::Neutral,
        bool $small = false,
        bool $fade = false,
        ?Icon $icon = null,
        array $attributes = [],
        string $extra = '',
        string $tag = 'div',
        bool $twoLines = false,
        bool $busy = false,
    ): string {
        $modifier = $message === '' ? '' : $tone->modifier();
        $fade = $fade && $message !== '';
        $classes = 'inline-status'
            . ($small ? ' inline-status--sm' : '')
            . ($modifier === '' ? '' : ' ' . $modifier)
            . ($fade ? ' inline-status--fade' : '')
            . ($twoLines ? ' inline-status--two-lines' : '')
            . ($extra === '' ? '' : ' ' . $extra);
        $icon ??= $busy ? Icon::BusySpinner : $tone->icon();

        $html = '<' . ViewEscape::escape($tag) . ' class="' . ViewEscape::escape($classes) . '"';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        if ($message === '') {
            return $html . '></' . ViewEscape::escape($tag) . '>';
        }

        return $html . '>'
            . ($icon === null ? '' : $icon->html(($busy ? 'fa-spin ' : '') . 'inline-status__icon'))
            . '<span class="inline-status__text">' . OptionName::marked($message) . '</span></' . ViewEscape::escape($tag) . '>';
    }

    /**
     * One status line whose message is markup, for a message that sets a few words apart. The
     * caller escapes every text in it. `$advice` is what to do about what the message says, as
     * text, which follows the message after a space in the same paragraph and in the text color, so
     * the tone's color marks only what happened and the advice wraps under the message's text.
     *
     * @param string     $messageHtml The message, as HTML whose texts are escaped.
     * @param StatusTone $tone        The color and the icon the line leads with.
     * @param bool       $small       The caption size.
     * @param string     $advice      What to do about it, as text, or '' for none.
     * @param array<string, string|true> $attributes The line's own attributes, such as a role, as {@see html()} takes them.
     * @param string     $extra       Further classes on the line, such as a hook that places it.
     */
    public static function markupHtml(string $messageHtml, StatusTone $tone = StatusTone::Neutral, bool $small = false, string $advice = '', array $attributes = [], string $extra = ''): string
    {
        if ($messageHtml === '') {
            return self::html('', $tone, $small, attributes: $attributes, extra: $extra);
        }
        $icon = $tone->icon();
        $own = '';
        foreach ($attributes as $name => $value) {
            $own .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return '<div class="' . ViewEscape::escape('inline-status' . ($small ? ' inline-status--sm' : '') . ($tone->modifier() === '' ? '' : ' ' . $tone->modifier()) . ($extra === '' ? '' : ' ' . $extra)) . '"' . $own . '>'
            . ($icon === null ? '' : $icon->html('inline-status__icon'))
            . '<span class="inline-status__text">' . $messageHtml
            . ($advice === '' ? '' : ' <span class="inline-status__advice">' . ViewEscape::escape($advice) . '</span>')
            . '</span></div>';
    }

    /** An error line, announced as an alert. */
    public static function error(string $message, bool $small = false): string
    {
        return self::html($message, StatusTone::Error, small: $small, attributes: ['role' => 'alert']);
    }
}
