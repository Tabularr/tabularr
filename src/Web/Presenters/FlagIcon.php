<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * Renders every flag `<img>` tag in the app, from Twitter's Twemoji flat rectangular SVG
 * set.
 */
final class FlagIcon
{
    /**
     * Where the vendored flags live.
     *
     * The 258 country flags of Twemoji 14.0.3, which is every Regional Indicator Symbol pair
     * {@see glyphToCodepoints()} can produce, are under `web/assets/flags/`. They used to be
     * fetched from `cdn.jsdelivr.net` at `@latest`, which put a third-party origin in
     * `img-src` and a moving version behind every language cell, and left an install with no
     * outbound network showing a broken image per row.
     */
    private const string TWEMOJI_BASE = '/assets/flags/';

    /**
     * Renders a utf: spec as a Twemoji flag `<img>` when it is a country-flag emoji,
     * meaning a Regional Indicator Symbol pair.
     *
     * It returns null when the glyph is not a flag, and the caller then falls back to a
     * plain &lt;span class="utf-icon"&gt;.
     *
     * @param string $spec e.g. "utf:🇺🇸"
     * The image's text is what a screen reader reads for it. A flag drawn beside its written
     * language, which `$nameBeside` says, gets an empty text and no title, so the language is
     * read once, from the words. A flag drawn alone keeps the flag's emoji as its text and the
     * language as its title, because a copy of a Media Table row carries the emoji.
     *
     * @param string|null $title Optional title attribute, e.g. "English".
     *                            Use {@see \App\Core\Utils\LanguageUtils::getNameFromIso2()} to
     *                            resolve an ISO code like "EN" → "English".
     * @param bool $nameBeside Whether the language is written beside the flag.
     */
    public static function renderFlagImg(string $spec, ?string $title = null, bool $nameBeside = false): ?string
    {
        if (!str_starts_with($spec, 'utf:')) {
            return null;
        }

        $glyph = substr($spec, 4);
        $codepoints = self::glyphToCodepoints($glyph);
        if ($codepoints === []) {
            return null;
        }

        $src = self::TWEMOJI_BASE . implode('-', $codepoints) . '.svg';
        $named = $title !== null && $title !== '';
        $alt = $nameBeside ? '' : ViewEscape::escape($glyph);

        $titleAttr = '';
        if ($named && !$nameBeside) {
            $titleAttr = ' data-tooltip="' . ViewEscape::escape($title) . '"';
        }

        return sprintf(
            '<img src="%s" alt="%s" class="utf-flag-img"%s>',
            ViewEscape::escape($src),
            $alt,
            $titleAttr,
        );
    }

    /**
     * Converts a Regional Indicator Symbol pair to lowercase hex codepoint strings, so
     * "🇺🇸" becomes ["1f1fa", "1f1f8"].
     *
     * RIS codepoints run from U+1F1E6, for 'A', through U+1F1FF, for 'Z'.
     *
     * @return string[]
     */
    public static function glyphToCodepoints(string $glyph): array
    {
        $len = mb_strlen($glyph, 'UTF-8');
        if ($len !== 2) {
            return [];
        }

        $cps = [];
        for ($i = 0; $i < $len; $i++) {
            $cp = mb_ord(mb_substr($glyph, $i, 1, 'UTF-8'), 'UTF-8');
            if ($cp === false || $cp < 0x1F1E6 || $cp > 0x1F1FF) {
                return [];
            }
            $cps[] = dechex($cp);
        }
        return $cps;
    }
}
