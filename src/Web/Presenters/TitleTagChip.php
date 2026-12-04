<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Library\TitleTags\Models\TitleTag;
use App\Web\Config\Icon;

/**
 * The one place a title tag chip is built.
 *
 * Copied into each view with its own `$chipColor` closure, the markup drifts. One renderer
 * means one answer to what a tag looks like.
 *
 * The markup carries the tag's color, its palette fill and its icon, or a dot when it has a
 * color and no icon. `web/assets/css/app/tag-chip.css` paints it in the style the root
 * element's `data-tag-style` names, so nothing here branches on the style.
 *
 * `web/assets/js/app/tag-chip.js` is the browser-side twin, and
 * {@see \Tests\Unit\Web\Presenters\TitleTagChipParityTest} renders the same fixtures both
 * tests read, so the two cannot drift apart. Nothing else spells `title-tag-chip` out,
 * which {@see \Tests\Unit\Web\Views\TitleTagChipHasOneRendererTest} enforces.
 */
final readonly class TitleTagChip
{
    /** The class every chip carries, which a reader of the markup finds chips by. */
    public const string CLASS_NAME = 'title-tag-chip';

    /**
     * One tag's chip.
     *
     * A chip with an href is an anchor carrying `data-temp-filter`, which is what
     * opens the Media Table filtered to the tag; without one it is a span.
     *
     * @param TitleTag|array{key?: string, label?: string, color?: string, icon?: string} $tag
     *        the model, or the row shape {@see MediaRowPresenter} carries
     * @param bool $automatic the assignment is owned by a rule or a mapping, so it
     *        gets the wand marker and cannot be removed by hand
     * @param array<string, string> $attributes extra attributes, as for {@see self::plain()}
     */
    public static function render(
        TitleTag|array $tag,
        ?string $href = null,
        bool $automatic = false,
        ?string $tooltip = null,
        string $extraClass = '',
        array $attributes = [],
    ): string {
        if ($tag instanceof TitleTag) {
            $label = $tag->label;
            $stored = $tag->color;
            $icon = (string) $tag->icon;
        } else {
            $label = (string) ($tag['label'] ?? '');
            $stored = $tag['color'] ?? null;
            $icon = (string) ($tag['icon'] ?? '');
        }
        $color = TitleTag::cssColor($stored);

        return self::chip(
            label: $label,
            color: $color,
            fill: TitleTag::cssFill($stored),
            iconHtml: match (true) {
                $icon !== '' => '<i class="fa-solid ' . ViewEscape::escape($icon) . '" aria-hidden="true"></i>',
                $color !== null => '<span class="title-tag-chip-dot" aria-hidden="true"></span>',
                default => '',
            },
            href: $href,
            automatic: $automatic,
            tooltip: $tooltip,
            extraClass: $extraClass,
            attributes: $attributes,
        );
    }

    /**
     * A chip that stands for something other than one tag: the "+3" overflow
     * marker, the collapsed "5 tags" chip, the tag modal's live preview.
     *
     * The first two carry no color of their own; CSS paints them in `--text-muted`
     * so they read as the neutral member of the same family rather than as a
     * separate style.
     *
     * @param string $iconHtml a leading glyph, already rendered, from the Icon catalog
     *        rather than from a tag's own icon
     * @param string $innerHtml markup that belongs inside the chip after its label,
     *        which is how the collapsed chip carries its hover panel
     * @param array<string, string> $attributes extra attributes; an empty value
     *        renders the attribute bare, the way `data-title-tag-hover` needs it
     */
    public static function plain(
        string $label,
        string $extraClass = '',
        ?string $tooltip = null,
        string $iconHtml = '',
        string $innerHtml = '',
        array $attributes = [],
    ): string {
        return self::chip(
            label: $label,
            color: null,
            fill: null,
            iconHtml: $iconHtml,
            href: null,
            automatic: false,
            tooltip: $tooltip,
            extraClass: $extraClass,
            innerHtml: $innerHtml,
            attributes: $attributes,
        );
    }

    /**
     * The canonical markup, and the only writer of it.
     *
     * Attribute order is fixed rather than incidental: the JS twin emits the same
     * string, and the parity test compares strings. The label sits in its own element
     * because a flex item that is a bare text node cannot end in an ellipsis.
     *
     * @param array<string, string> $attributes
     */
    private static function chip(
        string $label,
        ?string $color,
        ?string $fill,
        string $iconHtml,
        ?string $href,
        bool $automatic,
        ?string $tooltip,
        string $extraClass,
        string $innerHtml = '',
        array $attributes = [],
    ): string {
        $classes = self::CLASS_NAME;
        if ($automatic) {
            $classes .= ' is-automatic';
        }
        if ($extraClass !== '') {
            $classes .= ' ' . $extraClass;
        }

        $html = '<' . ($href === null ? 'span' : 'a') . ' class="' . ViewEscape::escape($classes) . '"';
        if ($href !== null) {
            $html .= ' href="' . ViewEscape::escape($href) . '" data-temp-filter';
        }
        if ($tooltip !== null && $tooltip !== '') {
            $html .= ' data-tooltip="' . ViewEscape::escape($tooltip) . '"';
        }
        foreach ($attributes as $name => $value) {
            $html .= $value === '' ? ' ' . $name : ' ' . $name . '="' . ViewEscape::escape($value) . '"';
        }
        if ($color !== null) {
            $style = '--title-tag-color:' . $color . ($fill === null ? '' : ';--title-tag-fill:' . $fill);
            $html .= ' style="' . ViewEscape::escape($style) . '"';
        }

        return $html . '>'
            . $iconHtml
            . '<span class="title-tag-chip-label">' . ViewEscape::escape($label) . '</span>'
            . ($automatic ? Icon::AutomaticRule->html('title-tag-chip-auto') : '')
            . $innerHtml
            . '</' . ($href === null ? 'span' : 'a') . '>';
    }
}
