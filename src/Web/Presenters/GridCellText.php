<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * A media grid cell's HTML as the text it reads on screen, for Copy Rows as Text.
 *
 * It reads a cell as `cellText()` in `web/assets/js/app/copy-rows.js` reads it in the browser,
 * which copies the rows the grid holds. `tests/Fixtures/MediaGrid/selection-text.json` holds the
 * two to one output. The cells it reads are the escaped markup {@see MediaRowPresenter} writes,
 * so an element's text is what lies between its tags.
 */
final class GridCellText
{
    /** The characters JavaScript's `\s` and `trim()` take as white space. */
    private const string SPACE = '\t\n\x{0B}\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    /** An element's start tag: its name, then what follows up to its end. */
    private const string START_TAG = '#<([a-zA-Z][^\t\n\f\r />]*)([^>]*)>#';

    /** One attribute of a start tag: its name, then its value in one of three quotings. */
    private const string ATTRIBUTE = '#([^\t\n\f\r />"\'=]+)(?:[\t\n\f\r ]*=[\t\n\f\r ]*(?:"([^"]*)"|\'([^\']*)\'|([^\t\n\f\r >]+)))?#';

    /** A Unicode icon as {@see FileIcon} and {@see IconSpecRenderer} write it, its glyph captured. */
    private const string UTF_ICON = '#<span class="utf-icon">([^<]*)</span>#';


    private function __construct() {}

    /**
     * The cell's text with every run of white space read as one space. A Unicode icon is an
     * icon like any other and adds nothing beside text, and title tag chips read as a list
     * joined by ", ". A cell that shows only an icon reads as the first element's
     * `aria-label`, `title`, or an image's `alt`, else as its Unicode glyphs.
     */
    public static function fromHtml(string $html): string
    {
        if (!str_contains($html, '<') && !str_contains($html, '&')) {
            return self::clean($html);
        }
        $glyphs = '';
        $html = (string) preg_replace_callback(self::UTF_ICON, static function (array $match) use (&$glyphs): string {
            $glyphs .= $match[1];
            return '';
        }, $html);
        // The start of a title tag chip, the overflow count's included, as TitleTagChip writes it.
        $chipStart = '#<(?:a|span)\b[^>]*?\bclass="' . preg_quote(TitleTagChip::CLASS_NAME, '#') . '(?=[ "])#';
        $chips = 0;
        $html = (string) preg_replace_callback($chipStart, static function (array $match) use (&$chips): string {
            return ($chips++ === 0 ? '' : ', ') . $match[0];
        }, $html);
        $text = self::clean(self::decode(strip_tags($html)));
        if ($text !== '') {
            return $text;
        }
        $name = self::clean(self::iconName($html));

        return $name !== '' ? $name : self::clean(self::decode($glyphs));
    }

    /** Text with each run of white space as one space and none at either end. */
    public static function clean(string $text): string
    {
        $spaced = (string) preg_replace('/[' . self::SPACE . ']+/u', ' ', $text);

        return (string) preg_replace('/^ | $/', '', $spaced);
    }

    /**
     * The name the first element carrying one gives: its `aria-label`, else its `title`, else
     * its `alt`. An element counts when it has an `aria-label` or a `title`, or is an `img` with
     * an `alt`, as the selector `[aria-label], [title], img[alt]` picks it.
     */
    private static function iconName(string $html): string
    {
        if (preg_match_all(self::START_TAG, $html, $tags, PREG_SET_ORDER) === false) {
            return '';
        }
        foreach ($tags as $tag) {
            $attributes = self::attributes($tag[2]);
            $named = isset($attributes['aria-label']) || isset($attributes['title'])
                || (strtolower($tag[1]) === 'img' && isset($attributes['alt']));
            if (!$named) {
                continue;
            }
            foreach (['aria-label', 'title', 'alt'] as $name) {
                if (($attributes[$name] ?? '') !== '') {
                    return $attributes[$name];
                }
            }

            return '';
        }

        return '';
    }

    /**
     * A start tag's attributes by lowercased name, their values decoded. The first of a name
     * wins, as an HTML parser keeps it.
     *
     * @return array<string, string>
     */
    private static function attributes(string $source): array
    {
        if (preg_match_all(self::ATTRIBUTE, $source, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
            return [];
        }
        $attributes = [];
        foreach ($matches as $match) {
            $name = strtolower((string) $match[1]);
            if (!isset($attributes[$name])) {
                $attributes[$name] = self::decode($match[2] ?? $match[3] ?? $match[4] ?? '');
            }
        }

        return $attributes;
    }

    /** Character references read as the characters they name. */
    private static function decode(string $text): string
    {
        return str_contains($text, '&')
            ? html_entity_decode($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8')
            : $text;
    }
}
