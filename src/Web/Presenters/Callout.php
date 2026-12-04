<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\SettingsPath;
use App\Web\Config\Icon;
use App\Web\Help\HelpTip;

/**
 * A callout: an optional leading icon and one flow container, in a box of its tone.
 *
 * Every callout a view, a controller or a presenter draws comes from here, and `app/callout`
 * is the twin for the ones a script builds or fills. Its text passes through
 * {@see NoBreakText}, so a sentence never begins with a word left alone at a line's end and a
 * number never leaves its unit. docs/STYLE_GUIDELINES.md "Callout" covers the tones.
 *
 * A callout given a {@see HelpTip} is a tip that teaches how to use what is beside it, and it
 * draws an X after its icon that hides it for good. The X posts the tip's key to
 * `/notices/dismiss` through the `tip.hide` action, the view leaves out a tip that
 * {@see HelpTipCallout::shows()} says was hidden, and Show Hidden Tips Again on Settings →
 * General shows them all again. A callout that warns, reports an error, or says something about
 * the file on screen is not a tip and never takes one.
 */
final readonly class Callout
{
    /**
     * One callout. An empty body with no icon draws an empty holder, which takes no room
     * until a script fills it. An attribute whose value is `true` is written bare, and one
     * that is `false` is left out.
     *
     * @param string                          $body       The flow content, as markup the caller escaped.
     * @param CalloutTone                     $tone       The fill, the edge and the icon's color.
     * @param Icon|null                       $icon       The leading icon, or none.
     * @param bool                            $small      The size beside a control.
     * @param bool                            $break      Breaks a quoted path or another long value anywhere.
     * @param array<string, string|bool>      $attributes The element's own attributes, such as an id or a role.
     * @param string                          $extra      Further classes on the element, such as a hook.
     * @param 'div'|'p'|'aside'|'section'     $tag        The element.
     * @param 'span'|'div'|''                 $bodyTag    The flow container, or `''` for the body alone.
     * @param string                          $trailing   A control after the body, which then flows in `.callout-body`.
     * @param HelpTip|null                    $tip        The tip this callout is, which draws the X that hides it.
     */
    public static function html(
        string $body,
        CalloutTone $tone = CalloutTone::Accent,
        ?Icon $icon = null,
        bool $small = false,
        bool $break = false,
        array $attributes = [],
        string $extra = '',
        string $tag = 'div',
        string $bodyTag = 'span',
        string $trailing = '',
        ?HelpTip $tip = null,
    ): string {
        $start = self::start($tone, $small, $break, $attributes, $extra, $tag, $tip);
        if ($body === '' && $trailing === '' && $icon === null) {
            return $start . self::end($tag);
        }
        $body = NoBreakText::html($body);
        if ($trailing !== '') {
            $content = '<div class="callout-body">' . $body . '</div>' . $trailing;
        } else {
            $content = $bodyTag === '' ? $body : '<' . $bodyTag . '>' . $body . '</' . $bodyTag . '>';
        }

        return $start . ($icon === null ? '' : $icon->html()) . self::hideButton($tip) . $content . self::end($tag);
    }

    /**
     * The start of a callout whose body the view writes, up to `close()`.
     *
     * It starts an output buffer that `close()` reads, so the body passes through
     * {@see NoBreakText} like any other callout's. The view writes the flow container itself.
     *
     * @param array<string, string|bool>  $attributes The element's own attributes, such as an id or a role.
     * @param 'div'|'p'|'aside'|'section' $tag        The element.
     * @param HelpTip|null                $tip        The tip this callout is, which draws the X that hides it.
     */
    public static function open(
        CalloutTone $tone = CalloutTone::Accent,
        ?Icon $icon = null,
        bool $small = false,
        bool $break = false,
        array $attributes = [],
        string $extra = '',
        string $tag = 'div',
        ?HelpTip $tip = null,
    ): string {
        ob_start();

        return self::start($tone, $small, $break, $attributes, $extra, $tag, $tip)
            . ($icon === null ? '' : $icon->html()) . self::hideButton($tip);
    }

    /**
     * The callout `open()` started, with its body joined, and its end.
     *
     * @param 'div'|'p'|'aside'|'section' $tag The element `open()` was given.
     */
    public static function close(string $tag = 'div'): string
    {
        $buffered = ob_get_clean();

        return ($buffered === false ? '' : NoBreakText::html($buffered)) . self::end($tag);
    }

    private static function end(string $tag): string
    {
        return '</' . ViewEscape::escape($tag) . '>';
    }

    /**
     * The X of a tip. It follows the icon in the markup, so the body `open()` leaves to the view
     * can follow it, and `.callout-hide` sets it at the end of the line.
     */
    private static function hideButton(?HelpTip $tip): string
    {
        if ($tip === null) {
            return '';
        }

        return '<button type="button" class="btn btn--icon btn--xs btn--quiet callout-hide" data-action="tip.hide"'
            . ' data-notice-key="' . ViewEscape::escape($tip->noticeKey()) . '" aria-label="Hide this tip"'
            . ' data-tooltip="Hide this tip for good. Show Hidden Tips Again on ' . SettingsPath::General->value . ' brings it back.">'
            . Icon::Close->html() . '</button>';
    }

    /** @param array<string, string|bool> $attributes */
    private static function start(
        CalloutTone $tone,
        bool $small,
        bool $break,
        array $attributes,
        string $extra,
        string $tag,
        ?HelpTip $tip,
    ): string {
        $modifier = $tone->modifier();
        $classes = 'callout'
            . ($modifier === '' ? '' : ' ' . $modifier)
            . ($small ? ' callout--sm' : '')
            . ($break ? ' callout--break' : '')
            . ($tip === null ? '' : ' callout--tip')
            . ($extra === '' ? '' : ' ' . $extra);
        if ($tip !== null) {
            $attributes['data-help-tip'] = $tip->value;
        }

        $html = '<' . ViewEscape::escape($tag) . ' class="' . ViewEscape::escape($classes) . '"';
        foreach ($attributes as $name => $value) {
            if ($value === false) {
                continue;
            }
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return $html . '>';
    }
}
