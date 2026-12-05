<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;
use App\Web\Help\HelpPages;

/**
 * The markup of a help page's body: its sections and steps, callouts, code, tables, names and shots.
 *
 * `tools/build-help.php` calls it through the page format's ports when it builds `help/`, and
 * `help-page.css` draws it. Every argument named `…Html` is escaped already.
 */
final class HelpPageMarkup
{
    /** The highlighter's one-letter token classes, each with this stylesheet's own name. */
    private const array TOKEN_CLASSES = [
        'k' => 'help-code-key',
        's' => 'help-code-string',
        'n' => 'help-code-number',
        'c' => 'help-code-comment',
        'p' => 'help-code-prompt',
        'v' => 'help-code-placeholder',
    ];

    /** What the head of a code block with marked values says about them. */
    private const string PLACEHOLDER_NOTE = 'Replace the highlighted values';

    /**
     * A `> [!NOTE]` as an info callout, and a `> [!CAUTION]` as a warning callout.
     */
    public static function callout(string $kind, string $bodyHtml): string
    {
        $caution = $kind === 'CAUTION';

        return Callout::html(
            '<div class="callout-body">' . $bodyHtml . '</div>',
            $caution ? CalloutTone::Warning : CalloutTone::Info,
            $caution ? Icon::StatusWarning : Icon::StatusInfo,
            extra: 'callout--prose',
            bodyTag: '',
        );
    }

    /**
     * A code block with a Copy button, above it beside the title, or beside the first line of a
     * block with no title. A console block copies its commands without the prompt, as the
     * website does. A block holding a placeholder says so in its head.
     *
     * @param string $codeHtml The highlighter's output, whose token classes become `TOKEN_CLASSES`.
     * @param Icon|null $icon The icon the title carries, such as the terminal's.
     */
    public static function code(string $language, string $title, string $codeHtml, ?Icon $icon = null): string
    {
        $marked = str_contains($codeHtml, '<span class="v">');
        $codeHtml = (string) preg_replace_callback(
            '/<span class="([a-z])">/',
            static fn(array $m): string => '<span class="' . (self::TOKEN_CLASSES[$m[1]] ?? self::TOKEN_CLASSES['c']) . '">',
            $codeHtml,
        );
        $lang = $language === '' ? '' : ' data-lang="' . ViewEscape::escape($language) . '"';
        $pre  = '<pre' . $lang . '>' . $codeHtml . '</pre>';
        $copy = '<button type="button" class="btn btn--sm btn--ghost" data-action="clipboard.copy"'
            . ' data-copy-text="' . ViewEscape::escape(self::copyText($language, $codeHtml)) . '">' . Icon::CopyAction->html() . ' Copy</button>';
        if ($title === '' && !$marked) {
            return '<div class="help-code help-code--bare">' . $pre . $copy . '</div>';
        }
        $note = $marked ? '<span class="help-code-note">' . self::PLACEHOLDER_NOTE . '</span>' : '';

        return '<div class="help-code"><div class="help-code-head"><span>' . ($icon === null ? '' : $icon->html('help-mark-icon')) . ViewEscape::escape($title) . '</span>'
            . ($marked ? '<span class="help-code-actions">' . $note . $copy . '</span>' : $copy) . '</div>' . $pre . '</div>';
    }

    /** What Copy takes: the whole block, or the commands of a console block that has any. */
    private static function copyText(string $language, string $codeHtml): string
    {
        $text = html_entity_decode(strip_tags($codeHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $commands = $language === 'console'
            ? array_filter(explode("\n", $text), static fn(string $line): bool => str_starts_with($line, '$ '))
            : [];

        return $commands === [] ? $text : implode("\n", array_map(static fn(string $line): string => substr($line, 2), $commands));
    }

    /**
     * The pages under a page or a group, as the rows of the Help page with their facts below.
     * A task's row carries its icon and Run Task's labels as small badges.
     *
     * @param string $summary One plain sentence that counts the pages, or empty.
     * @param int $level The level of a group's heading: 3 under a section's heading, and 2 under the page's title.
     * @param list<array{title: string, note: string, items: list<array{title: string, href: ?string, description: string, icon: string, labels: list<array{text: string, tone: string, title: string}>, facts: list<array{label: string, value: string}>}>}> $groups
     */
    public static function pageList(string $summary, array $groups, int $level): string
    {
        $html = '<div class="help-pages">';
        if ($summary !== '') {
            $html .= '<p class="help-pages-summary">' . ViewEscape::escape($summary) . '</p>';
        }
        foreach ($groups as $group) {
            if ($group['title'] !== '') {
                $html .= '<h' . $level . ' class="help-pages-head">' . ViewEscape::escape($group['title']) . '</h' . $level . '>';
            }
            if ($group['note'] !== '') {
                $html .= '<p class="help-pages-note">' . ViewEscape::escape($group['note']) . '</p>';
            }
            $html .= '<ul class="help-list">';
            foreach ($group['items'] as $item) {
                $icon   = $item['icon'] === '' ? '' : '<i class="fa-solid ' . ViewEscape::escape($item['icon']) . ' help-list-icon" aria-hidden="true"></i>';
                $labels = '';
                foreach ($item['labels'] as $label) {
                    $labels .= Badge::html(
                        $label['text'],
                        BadgeTone::tryFrom($label['tone'] === BadgeTone::Muted->value ? '' : $label['tone']) ?? BadgeTone::Neutral,
                        small: true,
                        attributes: $label['title'] === '' ? [] : ['data-tooltip' => $label['title']],
                    );
                }
                $text = '<span class="help-list-title">' . $icon . ViewEscape::escape($item['title'])
                    . ($labels === '' ? '' : '<span class="help-pages-labels">' . $labels . '</span>') . '</span>'
                    . '<span class="help-list-desc">' . ViewEscape::escape($item['description']) . '</span>';
                foreach ($item['facts'] as $fact) {
                    $text .= '<span class="help-pages-fact">' . ViewEscape::escape($fact['label'])
                        . ' <span class="help-pages-fact-value">' . ViewEscape::escape($fact['value']) . '</span></span>';
                }
                $html .= '<li>' . ($item['href'] === null
                    ? '<span class="help-list-item">' . $text . '</span>'
                    : '<a class="help-list-item" href="' . ViewEscape::escape($item['href']) . '">' . $text . '</a>') . '</li>';
            }
            $html .= '</ul>';
        }

        return $html . '</div>';
    }

    /**
     * Tabs showing one of several versions of a step. `help-panel.js` switches them, and the
     * same label switches on every block of the page.
     *
     * @param list<array{slug: string, label: string, bodyHtml: string}> $tabs
     */
    public static function tabs(int $number, array $tabs): string
    {
        $bar    = '';
        $panels = '';
        foreach ($tabs as $index => $tab) {
            $slug    = ViewEscape::escape($tab['slug']);
            $first   = $index === 0;
            $bar    .= '<button type="button" class="chip' . ($first ? ' is-active' : '') . '" role="tab" aria-selected="' . ($first ? 'true' : 'false') . '"'
                . ($first ? '' : ' tabindex="-1"') . ' data-action="help.tab" data-help-tab="' . $slug . '"'
                . ' id="help-tab-' . $number . '-' . $slug . '" aria-controls="help-tabpanel-' . $number . '-' . $slug . '">' . ViewEscape::escape($tab['label']) . '</button>';
            $panels .= '<div class="help-tabs-panel" id="help-tabpanel-' . $number . '-' . $slug . '" role="tabpanel" aria-labelledby="help-tab-' . $number . '-' . $slug . '" data-help-tab-panel="' . $slug . '"'
                . ($first ? '' : ' hidden') . '>' . "\n" . trim($tab['bodyHtml']) . "\n</div>";
        }

        return '<div class="help-tabs" data-help-tabs><div class="help-tabs-bar" role="tablist" aria-label="Versions of this step">' . $bar . '</div>' . $panels . '</div>';
    }

    /**
     * An explanation that stays closed until the reader clicks its label, as a reference
     * disclosure opens in the flow.
     */
    public static function fold(string $labelHtml, string $bodyHtml): string
    {
        return '<details class="reference-disclosure reference-disclosure--prose help-fold"><summary>' . $labelHtml . '</summary>'
            . '<div class="help-fold-body">' . "\n" . trim($bodyHtml) . "\n</div></details>";
    }

    /** A code span, as the app sets a name another program writes. */
    public static function inlineCode(string $codeHtml): string
    {
        return '<code class="code-token code-token--wrap">' . $codeHtml . '</code>';
    }

    /** A part of a code span that stays on one line, such as a short command or a flag. */
    public static function inlineCodeKept(string $codeHtml): string
    {
        return '<span class="code-token__keep">' . $codeHtml . '</span>';
    }

    /** The icon a table's header cell carries before its text, gold for something held back. */
    public static function headerIcon(Icon $icon, bool $gold): string
    {
        return $icon->html($gold ? 'help-mark-icon help-mark-icon--gold' : 'help-mark-icon');
    }

    /**
     * A table, as a data table in the page's column that scrolls in its own box when too wide.
     *
     * @param bool $keepFirst Whether the first column's short labels stay on one line.
     */
    public static function table(string $sectionsHtml, bool $keepFirst): string
    {
        return '<div class="help-table-box' . ($keepFirst ? ' help-table-box--kept' : '') . '">'
            . '<table class="data-table data-table--flush data-table--prose">' . $sectionsHtml . '</table></div>';
    }

    /**
     * A part of the page outside the steps, with its `##` heading as its header, or with no
     * header for the text before the first heading.
     *
     * @param string|null $id The heading's anchor, or null when the section has no heading.
     */
    public static function section(?string $id, string $titleHtml, string $bodyHtml): string
    {
        return self::block('section', null, $id, $titleHtml, $bodyHtml);
    }

    /** The numbered steps, an ordered list whose items are sections. */
    public static function steps(string $itemsHtml): string
    {
        return "<ol class=\"help-steps\">\n" . $itemsHtml . "\n</ol>";
    }

    /** One numbered step, whose number takes the place of a section's icon tile. */
    public static function step(int $number, string $id, string $titleHtml, string $bodyHtml): string
    {
        return self::block('li', $number, $id, $titleHtml, $bodyHtml);
    }

    /** A UI name written as `*Library Access*` that names no button and no menu item, in plain semibold. */
    public static function uiName(string $html): string
    {
        return '<span class="help-name">' . $html . '</span>';
    }

    /**
     * A UI name that names a button, drawn with a thin outline, and with the button's icon
     * before the name when the app draws the button as that icon alone.
     */
    public static function buttonName(string $html, ?string $glyph = null): string
    {
        $icon = $glyph === null ? '' : '<i class="fa-solid ' . ViewEscape::escape($glyph) . ' help-name-button-icon" aria-hidden="true"></i>';

        return '<span class="help-name help-name--outlined">' . $icon . $html . '</span>';
    }

    /** A UI name that names a menu item, drawn as a settings page draws a control it names. */
    public static function menuItemName(string $html): string
    {
        return '<span class="option-name">' . $html . '</span>';
    }

    /**
     * A reference such as `{setting:library_read_only}`, linked into the app when it has an
     * address, with the glyph of a page's or a task's icon where the page shows one.
     */
    public static function reference(string $name, ?string $href, ?string $glyph = null): string
    {
        $text = $glyph === null ? ViewEscape::escape($name) : self::withIcon($name, $glyph);

        return $href === null
            ? '<span class="help-name">' . $text . '</span>'
            : '<a class="reference-link" href="' . ViewEscape::escape($href) . '">' . $text . '</a>';
    }

    /** The warning icon before a caveat, as an option's own description draws it. */
    public static function caveat(): string
    {
        return Icon::StatusWarning->html('caveat-icon');
    }

    /** A name with its icon before it, the icon kept on one line with the name's first word. */
    private static function withIcon(string $name, string $glyph): string
    {
        $words = explode(' ', $name, 2);

        return '<span class="help-name-keep"><i class="fa-solid ' . ViewEscape::escape($glyph) . ' help-name-icon" aria-hidden="true"></i>'
            . ViewEscape::escape($words[0]) . '</span>' . (isset($words[1]) ? ' ' . ViewEscape::escape($words[1]) : '');
    }

    /**
     * A shot in both themes' files, of which the stylesheet shows the app's theme. It is a button
     * that opens the shot at its full size. A shot with no file yet draws nothing, caption included.
     *
     * @param bool $hasLight Whether the light theme's file exists. Without it both themes show the dark file.
     * @param string $darkSize The dark file's `width` and `height` attributes, or empty.
     * @param string $lightSize The light file's, or empty.
     */
    public static function shot(string $name, string $alt, string $caption, bool $narrow, bool $exists, bool $hasLight, string $darkSize = '', string $lightSize = ''): string
    {
        if (!$exists) {
            return '';
        }
        $text = ViewEscape::escape($alt);
        $frame = '<button type="button" class="help-shot" data-action="help.shot" data-tooltip="Enlarge">'
            . '<img class="help-shot-dark" src="' . self::shotUrl('dark', $name) . '" alt="' . $text . '"' . $darkSize . ' loading="lazy">'
            . '<img class="help-shot-light" src="' . self::shotUrl($hasLight ? 'light' : 'dark', $name) . '" alt="' . $text . '"' . ($hasLight ? $lightSize : $darkSize) . ' loading="lazy">'
            . '</button>';
        $figcaption = $caption === '' ? '' : '<figcaption>' . ViewEscape::escape($caption) . '</figcaption>';

        return '<figure class="help-figure' . ($narrow ? ' help-figure--narrow' : '') . '">' . $frame . $figcaption . '</figure>';
    }

    /**
     * A section or a step: its header with the number's tile and the heading, then its body.
     * A body left empty, as by a shot with no file, draws no box.
     */
    private static function block(string $tag, ?int $number, ?string $id, string $titleHtml, string $bodyHtml): string
    {
        $parts = [];
        if ($id !== null) {
            $tile = $number === null ? '' : '<span class="icon-tile icon-tile--sm" aria-hidden="true"><span class="help-step-number">' . $number . '</span></span>';
            $parts[] = '<header class="help-section-head">' . $tile
                . '<h2 id="' . ViewEscape::escape($id) . '">' . $titleHtml . '</h2></header>';
        }
        if (trim($bodyHtml) !== '') {
            $parts[] = '<div class="help-section-body">' . "\n" . trim($bodyHtml) . "\n</div>";
        }

        return $parts === [] ? '' : '<' . $tag . ' class="help-section">' . "\n" . implode("\n", $parts) . "\n</" . $tag . '>';
    }

    private static function shotUrl(string $theme, string $name): string
    {
        return ViewEscape::escape(HelpPages::PREFIX . '/shots/' . $theme . '/' . rawurlencode($name) . '.jpg');
    }
}
