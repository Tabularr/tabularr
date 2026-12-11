<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * The badge, a read-only label that names a state, a count or a fact.
 *
 * Every badge a view draws comes from here, and `app/badge` is the twin for the ones a
 * script builds. Both follow the badge catalog entry in docs/STYLE_GUIDELINES.md. A badge
 * whose label is markup, such as an icon between two words, opens with `open()`, and the
 * view writes the label and then `close()`.
 */
final readonly class Badge
{
    /**
     * One badge. An attribute whose value is `true` is written bare.
     *
     * @param string                       $text       The label, as text.
     * @param BadgeTone                    $tone       The fill, the edge and the text color.
     * @param bool                         $small      The size for a dense row.
     * @param bool                         $mono       The code font, for a codec, a language or a path.
     * @param bool                         $wrap       Let a long value, such as a path, wrap with a small corner; never a sentence.
     * @param bool                         $fit        Shrink to the room the row leaves and end a cut label with an ellipsis.
     * @param Icon|null                    $icon       An icon before the label.
     * @param bool                         $dot        The live state dot before the label.
     * @param array<string, string|true>   $attributes The badge's own attributes, such as a title.
     * @param string                       $extra      Further classes on the badge, such as a hook.
     * @param 'span'|'a'|'small'|'div'|'button' $tag The element, `a` for a badge that links and `button` for one that opens something, as an alert chip does.
     */
    public static function html(
        string $text,
        BadgeTone $tone = BadgeTone::Neutral,
        bool $small = false,
        bool $mono = false,
        bool $wrap = false,
        bool $fit = false,
        ?Icon $icon = null,
        bool $dot = false,
        array $attributes = [],
        string $extra = '',
        string $tag = 'span',
    ): string {
        return self::open($tone, $small, $mono, $wrap, $fit, $attributes, $extra, $tag)
            . ($dot ? StateDot::html() : '')
            . ($icon === null ? '' : $icon->html())
            . ViewEscape::escape($text) . self::close($tag);
    }

    /**
     * Several chips as the parts of one line, which stand the gap every line of parts uses apart,
     * or '' for none.
     *
     * @param list<array{text: string, tone: BadgeTone}> $badges
     * @param bool $small The size for a dense row.
     */
    public static function parts(array $badges, bool $small = false): string
    {
        $chips = array_map(static fn(array $badge): string => self::html($badge['text'], $badge['tone'], small: $small), $badges);

        return $chips === [] ? '' : '<span class="parts">' . LineParts::htmlOf($chips) . '</span>';
    }

    /**
     * The start of a badge whose label the view writes, up to `close()`.
     *
     * @param BadgeTone                    $tone       The fill, the edge and the text color.
     * @param bool                         $small      The size for a dense row.
     * @param bool                         $mono       The code font, for a codec, a language or a path.
     * @param bool                         $wrap       Let a long value, such as a path, wrap with a small corner; never a sentence.
     * @param bool                         $fit        Shrink to the room the row leaves and end a cut label with an ellipsis.
     * @param array<string, string|true>   $attributes The badge's own attributes, such as a title.
     * @param string                       $extra      Further classes on the badge, such as a hook.
     * @param 'span'|'a'|'small'|'div'|'button' $tag The element, `a` for a badge that links and `button` for one that opens something, as an alert chip does.
     */
    public static function open(
        BadgeTone $tone = BadgeTone::Neutral,
        bool $small = false,
        bool $mono = false,
        bool $wrap = false,
        bool $fit = false,
        array $attributes = [],
        string $extra = '',
        string $tag = 'span',
    ): string {
        $modifier = $tone->modifier();
        $classes = 'badge'
            . ($small ? ' badge--sm' : '')
            . ($modifier === '' ? '' : ' ' . $modifier)
            . ($mono ? ' badge--mono' : '')
            . ($wrap ? ' badge--wrap' : '')
            . ($fit ? ' badge--fit' : '')
            . ($extra === '' ? '' : ' ' . $extra);

        $html = '<' . ViewEscape::escape($tag) . ' class="' . ViewEscape::escape($classes) . '"';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return $html . '>';
    }

    /**
     * The end of a badge `open()` started.
     *
     * @param 'span'|'a'|'small'|'div'|'button' $tag The element `open()` was given.
     */
    public static function close(string $tag = 'span'): string
    {
        return '</' . ViewEscape::escape($tag) . '>';
    }
}
