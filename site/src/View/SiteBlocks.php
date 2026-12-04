<?php

declare(strict_types=1);

namespace Site\View;

use Site\Content\AppNames;
use Site\Content\UiNameKind;
use Site\Markdown\Highlighter;
use Site\Markdown\Ports\BlockMarkup;
use Site\Markdown\Ports\SectionHeading;

/**
 * The website's markup of a callout, a code block, a table, the sections, the steps and the
 * names, which `site.css` draws and `site.js` gives a Copy button. A terminal block and a table
 * of fields or options carry the app's icon, as `SiteIcons` decides.
 */
final readonly class SiteBlocks implements BlockMarkup
{
    private const string NOTE_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/>'
        . '<path d="M12 8h.01M11 12h1v4h1"/></svg>';

    private const string CAUTION_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3.5 2.5 20h19L12 3.5z"/>'
        . '<path d="M12 10v4.5M12 17.5h.01"/></svg>';

    /** The tones of a task label with a look of their own. Any other draws as neutral. */
    private const array LABEL_TONES = ['muted', 'warning'];

    /** What the label of a code block with marked values says about them. */
    private const string PLACEHOLDER_NOTE = 'Replace the highlighted values';
    private const string PLACEHOLDER_SPAN = '<span class="' . Highlighter::PLACEHOLDER . '">';

    /** The longest first-column text, in characters, that a table keeps on one line. */
    private const int KEPT_LABEL_LENGTH = 40;

    private const string FOLD_ICON = '<svg class="docs-fold-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>';

    /**
     * @param AppNames|null $names The app's icons, or null to draw no block mark.
     */
    public function __construct(
        private ?AppNames $names = null,
    ) {}

    public function callout(string $kind, string $bodyHtml): string
    {
        $caution = $kind === 'CAUTION';

        return '<div class="callout' . ($caution ? ' caution' : '') . '">'
            . ($caution ? self::CAUTION_ICON : self::NOTE_ICON)
            . '<div>' . $bodyHtml . '</div></div>';
    }

    /**
     * A block holding a placeholder says so in its label, and an untitled one gets a label for that
     * note. An untitled block with no note has no label, so its Copy stands beside its first line.
     */
    public function code(string $language, string $title, string $codeHtml): string
    {
        $marked   = str_contains($codeHtml, self::PLACEHOLDER_SPAN);
        $note     = $marked ? '<span class="code-note">' . self::PLACEHOLDER_NOTE . '</span>' : '';
        $copy     = '<button class="copy" type="button">Copy</button>';
        $case     = SiteIcons::codeIcon($language, $title);
        $label    = match (true) {
            $title !== '' => '<div class="label"><span>' . ($case === null ? '' : $this->markIcon($case, 'docs-code-icon')) . Html::e($title) . '</span>'
                . ($marked ? '<span class="code-actions">' . $note . $copy . '</span>' : $copy) . '</div>',
            $marked       => '<div class="label">' . $note . $copy . '</div>',
            default       => '',
        };
        $lang = $language === '' ? '' : ' data-lang="' . Html::e($language) . '"';

        $pre  = '<pre' . $lang . '>' . $codeHtml . '</pre>';

        return $label === ''
            ? '<div class="code code--bare">' . $pre . $copy . '</div>'
            : '<div class="code">' . $label . $pre . '</div>';
    }

    public function pageList(string $summary, array $groups, int $level): string
    {
        $html = '<div class="docs-list">';
        if ($summary !== '') {
            $html .= '<p class="docs-list-summary">' . Html::e($summary) . '</p>';
        }
        foreach ($groups as $group) {
            if ($group['title'] !== '') {
                $html .= '<h' . $level . ' class="docs-list-head">' . Html::e($group['title']) . '</h' . $level . '>';
            }
            if ($group['note'] !== '') {
                $html .= '<p class="docs-list-note">' . Html::e($group['note']) . '</p>';
            }
            $html .= '<ul class="docs-list-items">';
            foreach ($group['items'] as $item) {
                $title = ($item['icon'] === '' ? '' : '<i class="fa-solid ' . Html::e($item['icon']) . ' docs-list-icon" aria-hidden="true"></i>') . Html::e($item['title']);
                $html .= '<li class="docs-list-item">'
                    . ($item['href'] === null ? '<span class="docs-list-title">' . $title . '</span>' : '<a class="docs-list-title" href="' . Html::e($item['href']) . '">' . $title . '</a>');
                if ($item['labels'] !== []) {
                    $html .= '<span class="docs-list-labels">';
                    foreach ($item['labels'] as $label) {
                        $tone   = in_array($label['tone'], self::LABEL_TONES, true) ? ' docs-list-label--' . $label['tone'] : '';
                        $html  .= '<span class="docs-list-label' . $tone . '"' . ($label['title'] === '' ? '' : ' title="' . Html::e($label['title']) . '"') . '>' . Html::e($label['text']) . '</span>';
                    }
                    $html .= '</span>';
                }
                if ($item['description'] !== '') {
                    $html .= '<p class="docs-list-desc">' . Html::e($item['description']) . '</p>';
                }
                if ($item['facts'] !== []) {
                    $html .= '<dl class="docs-list-facts">';
                    foreach ($item['facts'] as $fact) {
                        $html .= '<div><dt>' . Html::e($fact['label']) . '</dt><dd>' . Html::e($fact['value']) . '</dd></div>';
                    }
                    $html .= '</dl>';
                }
                $html .= '</li>';
            }
            $html .= '</ul>';
        }

        return $html . '</div>';
    }

    /**
     * The first tab shows until `site.js` restores the visitor's choice. Without the script, the
     * stylesheet shows every panel under its label and hides the bar.
     */
    public function tabs(int $number, array $tabs): string
    {
        $bar    = '';
        $panels = '';
        foreach ($tabs as $index => $tab) {
            $slug    = Html::e($tab['slug']);
            $tabId   = 'tab-' . $number . '-' . $slug;
            $panelId = 'tabpanel-' . $number . '-' . $slug;
            $first   = $index === 0;
            $bar    .= '<button type="button" role="tab" id="' . $tabId . '" aria-controls="' . $panelId . '" aria-selected="' . ($first ? 'true' : 'false') . '"'
                . ($first ? '' : ' tabindex="-1"') . ' data-tab="' . $slug . '">' . Html::e($tab['label']) . '</button>';
            $panels .= '<div class="docs-tabs-panel' . ($first ? ' is-on' : '') . '" id="' . $panelId . '" role="tabpanel" aria-labelledby="' . $tabId . '" data-panel="' . $slug . '">'
                . '<p class="docs-tabs-title">' . Html::e($tab['label']) . '</p>' . $tab['bodyHtml'] . '</div>';
        }

        return '<div class="docs-tabs" data-tabs><div class="docs-tabs-bar" role="tablist" aria-label="Versions of this step">' . $bar . '</div>' . $panels . '</div>';
    }

    /**
     * A native disclosure, so it opens without the script. `SearchIndexBuilder` reads this markup
     * to give a fold its own search result, and `site.js` opens the fold a result links to.
     */
    public function fold(string $id, string $labelHtml, string $bodyHtml): string
    {
        return '<details class="docs-fold" id="' . Html::e($id) . '"><summary>' . self::FOLD_ICON . '<span>' . $labelHtml . '</span></summary>'
            . '<div class="docs-fold-body">' . trim($bodyHtml) . '</div></details>';
    }

    public function inlineCode(string $codeHtml): string
    {
        return '<code>' . $codeHtml . '</code>';
    }

    public function inlineCodeKept(string $codeHtml): string
    {
        return '<span class="code-keep">' . $codeHtml . '</span>';
    }

    /**
     * A table too wide for its column scrolls in its own box, so the page never scrolls sideways.
     * A first column of short labels stays on one line. A table whose first column holds a longer
     * text, such as a skip reason, is marked `wrap-first`, so that column wraps with the rest. Its
     * head row shows in capitals when `SmallCaps` finds each head cell a word or a name.
     */
    public function table(string $sectionsHtml): string
    {
        $class = self::keepsFirstColumn($sectionsHtml) ? '' : ' class="wrap-first"';
        $marked = SiteIcons::markHeaders(SmallCaps::markTableHeads($sectionsHtml), fn(string $case): string => $this->markIcon(
            $case,
            in_array($case, SiteIcons::GOLD, true) ? 'docs-th-icon docs-th-icon--gold' : 'docs-th-icon',
        ));

        return '<div class="table-scroll"><table' . $class . '>' . $marked . '</table></div>';
    }

    /** The icon of an `Icon` case beside a block, or nothing when the names hold no glyph for it. */
    private function markIcon(string $case, string $class): string
    {
        $glyph = $this->names?->glyph($case);

        return $glyph === null ? '' : '<i class="fa-solid ' . Html::e($glyph) . ' ' . $class . '" aria-hidden="true"></i>';
    }

    /** Whether every row's first cell is a label short enough to stay on one line, in either copy. */
    public static function keepsFirstColumn(string $sectionsHtml): bool
    {
        preg_match_all('#<tr>\s*<td[^>]*>(.*?)</td>#s', $sectionsHtml, $cells);
        foreach ($cells[1] as $cellHtml) {
            $text = html_entity_decode(strip_tags($cellHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (mb_strlen(trim($text)) > self::KEPT_LABEL_LENGTH) {
                return false;
            }
        }

        return true;
    }

    /** A section draws no element of its own, so the page reads as one run of blocks. */
    public function section(?SectionHeading $heading, string $bodyHtml): string
    {
        return self::join($heading === null ? '' : $heading->html, $bodyHtml);
    }

    public function steps(string $itemsHtml): string
    {
        return "<ol class=\"steps\">\n" . $itemsHtml . "\n</ol>";
    }

    public function step(int $number, SectionHeading $heading, string $bodyHtml): string
    {
        return "<li>\n" . self::join($heading->html, $bodyHtml) . "\n</li>";
    }

    /**
     * A button draws with a thin outline, with its icon before the name when the app draws the
     * button as that icon alone, and a menu item stays on one line.
     */
    public function uiName(string $html, UiNameKind $kind, ?string $glyph = null): string
    {
        $class = match ($kind) {
            UiNameKind::Button   => 'ui-name ui-button',
            UiNameKind::MenuItem => 'ui-name ui-menu-item',
            UiNameKind::Plain    => 'ui-name',
        };
        $icon = $kind === UiNameKind::Button && $glyph !== null
            ? '<i class="fa-solid ' . Html::e($glyph) . ' ui-button-icon" aria-hidden="true"></i>'
            : '';

        return '<span class="' . $class . '">' . $icon . $html . '</span>';
    }

    public function reference(string $name, ?string $href, ?string $glyph): string
    {
        $text = $glyph === null ? Html::e($name) : self::withIcon($name, $glyph);

        return $href === null
            ? '<span class="ui-name">' . $text . '</span>'
            : '<a class="ui-name" href="' . Html::e($href) . '">' . $text . '</a>';
    }

    public function caveat(): string
    {
        return $this->markIcon(SiteIcons::CAVEAT, 'caveat-icon');
    }

    /**
     * A name with its icon before it. The icon and the name's first word stay on one line, so the
     * icon never ends a line alone.
     */
    public static function withIcon(string $name, string $glyph): string
    {
        $words = explode(' ', $name, 2);

        return '<span class="ui-keep"><i class="fa-solid ' . Html::e($glyph) . ' ui-icon" aria-hidden="true"></i>'
            . Html::e($words[0]) . '</span>' . (isset($words[1]) ? ' ' . Html::e($words[1]) : '');
    }

    /** Two runs of blocks with CommonMark's block separator between them, as one run renders. */
    private static function join(string $first, string $second): string
    {
        return $first === '' || $second === '' ? $first . $second : $first . "\n" . $second;
    }
}
