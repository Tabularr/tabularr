<?php

declare(strict_types=1);

namespace Site\View;

use Site\Content\AppNames;

/**
 * The Font Awesome glyphs a page of the website can show, which `tools/site-icons/build.py`
 * cuts from the app's font into `icons.woff2` and `icons.css`.
 *
 * A page shows the icon of each page and task it names, each menu group's icon, and the marks
 * `SiteBlocks` draws beside a block. `SiteIconsTest` fails when `icons.css` lacks one of them.
 */
final class SiteIcons
{
    /** The stylesheet and the font the build writes, relative to the site's folder. */
    public const string CSS = 'public/assets/icons.css';

    public const string FONT = 'public/assets/icons.woff2';

    /** The `Icon` case a titled terminal block shows in its label. */
    public const string TERMINAL = 'tool-viewer';

    /**
     * The `Icon` case a table's header cell shows before its text, by the cell's whole text.
     *
     * @var array<string, string>
     */
    public const array TABLE_HEADERS = [
        'Field'                    => self::OPTIONS,
        'Option'                   => self::OPTIONS,
        'Run option'               => self::OPTIONS,
        'Choice'                   => self::OPTIONS,
        'Works from the start'     => 'status-success',
        'Waits for Read and Write' => 'locked',
    ];

    /** The options icon, which marks a table of fields or options in its first header cell only. */
    public const string OPTIONS = 'options';

    /** The icon before a caveat in a description. */
    public const string CAVEAT = 'status-warning';

    /** The cases whose header icon takes the gold of something held back rather than the teal. */
    public const array GOLD = ['locked'];

    /** The `Icon` case a code block shows in its label: the terminal for a titled `console` block. */
    public static function codeIcon(string $language, string $title): ?string
    {
        return $language === 'console' && $title !== '' ? self::TERMINAL : null;
    }

    /**
     * Puts an icon before each header cell whose whole text `TABLE_HEADERS` names. The options
     * icon marks only a table's first header cell, so a table whose second column is an option
     * stays plain.
     *
     * @param \Closure(string): string $icon The markup of an `Icon` case's icon, given the case.
     */
    public static function markHeaders(string $sectionsHtml, \Closure $icon): string
    {
        return (string) preg_replace_callback('#<thead>.*?</thead>#s', static function (array $head) use ($icon): string {
            $marked = $head[0];
            preg_match_all('#<th(?:\s[^>]*)?>(.*?)</th>#s', $marked, $cells, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach (array_reverse($cells, true) as $index => $cell) {
                [$contentHtml, $at] = $cell[1];
                $case = self::TABLE_HEADERS[trim(html_entity_decode(strip_tags($contentHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'))] ?? null;
                if ($case !== null && ($case !== self::OPTIONS || $index === 0)) {
                    $marked = substr_replace($marked, $icon($case), $at, 0);
                }
            }

            return $marked;
        }, $sectionsHtml);
    }

    /**
     * Every glyph a page can show, sorted, such as `fa-plug`.
     *
     * @param list<string> $groupIcons The `Icon` case each menu group's `_group.md` names.
     * @return list<string>
     */
    public static function glyphs(AppNames $names, array $groupIcons): array
    {
        $glyphs = [...$names->referenceGlyphs(), ...$names->buttonGlyphs()];
        foreach ([...$groupIcons, self::TERMINAL, self::CAVEAT, ...array_values(self::TABLE_HEADERS)] as $case) {
            $glyph = $names->glyph($case);
            if ($glyph !== null) {
                $glyphs[] = $glyph;
            }
        }
        $glyphs[] = DocsNav::CATEGORIES_GLYPH;
        $glyphs = array_values(array_unique($glyphs));
        sort($glyphs, SORT_STRING);

        return $glyphs;
    }
}
