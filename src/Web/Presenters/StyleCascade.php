<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * One `@import` line of a layout's inline `<style>` cascade.
 *
 * All three layouts emit the same block: a `<style>` element holding one `@import
 * url(<href>) layer(<layer>);` per stylesheet, because `<link>` has no `layer` attribute
 * in any shipping browser and an unlayered sheet would beat every layered one.
 *
 * Borrowing JSON's quoting rules to produce a CSS string, as
 * `json_encode($href, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)` does, is not
 * wrong here. `JSON_HEX_TAG` keeps a `<` out, and a `<style>` element ends at the first
 * `</style` whatever the CSS between says. It is the one place in the views where the
 * four-flag form the rest of the repository uses cannot be applied, because
 * `JSON_HEX_QUOT` rewrites the quotes the URL needs as the six characters
 * backslash-u-0-0-2-2, which is not a CSS escape: CSS reads a backslash followed by `u` as
 * the letter `u`. The block that has to differ from the rule then looks like a call site
 * that is simply wrong.
 *
 * This class guarantees the escaping by construction. A URL is filtered to the characters
 * a same-origin asset path can contain, and a layer name to an identifier. No `"`, `<` or
 * newline survives, so the string cannot end its quotes, its rule or its element, and that
 * holds however the href was built. The layouts cannot say that for themselves, because
 * their hrefs come from `glob()` and `is_file()` over the asset root and are safe for
 * reasons a reader has to go and check.
 *
 * It filters rather than escapes. No escape sequence is correct in a CSS string, inside a
 * `<style>` element, in an HTML document, for every character at once, and a stylesheet
 * URL legitimately uses a small set of characters, so anything outside it is a mistake
 * worth dropping rather than encoding.
 */
final class StyleCascade
{
    /**
     * Characters a same-origin stylesheet URL is allowed to carry.
     *
     * The RFC 3986 unreserved set plus the delimiters these URLs use: `/` for the path,
     * `?`, `=` and `&` for the `?v=<filemtime>` cache buster, and `%` for an escape already
     * in the path. It excludes `"`, `<`, a backslash and whitespace.
     */
    private const string HREF_ALLOWED = '/[^A-Za-z0-9._~:\/?=&%-]+/';

    /** A CSS layer name is an identifier, and every one of ours is a single word. */
    private const string LAYER_ALLOWED = '/[^A-Za-z0-9_-]+/';

    /**
     * `@import url("…") layer(…);` with a trailing newline, ready to echo.
     *
     * Returns `''` when the href filters down to nothing, so a caller cannot emit an
     * `@import url("")` that resolves to the page itself.
     */
    public static function importRule(string $href, string $layer): string
    {
        $safeHref  = (string) preg_replace(self::HREF_ALLOWED, '', $href);
        $safeLayer = (string) preg_replace(self::LAYER_ALLOWED, '', $layer);

        if ($safeHref === '') {
            return '';
        }

        return $safeLayer === ''
            ? '@import url("' . $safeHref . '");' . "\n"
            : '@import url("' . $safeHref . '") layer(' . $safeLayer . ');' . "\n";
    }
}
