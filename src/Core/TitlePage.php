<?php

declare(strict_types=1);

namespace App\Core;

/**
 * The address of the Media Table opened on one title, `/media/title/{id}/{name}`.
 *
 * The route reads the id alone. The name is a readable segment that says what the link opens,
 * so a link whose title was renamed or moved still resolves. `titlePageUrl()` in app/core
 * builds the same address in the browser.
 */
final class TitlePage
{
    /** The longest name segment, cut at a word boundary. */
    private const int SLUG_MAX = 60;

    /**
     * The path that opens the title, with `$query` as its query string. A null or empty value
     * in `$query` is left out.
     *
     * @param array<string, string|int|null> $query
     */
    public static function path(int $titleId, string $name = '', array $query = []): string
    {
        $slug = self::slug($name);
        $query = array_filter($query, static fn(string|int|null $value): bool => $value !== null && $value !== '');

        return '/media/title/' . $titleId
            . ($slug === '' ? '' : '/' . rawurlencode($slug))
            . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    /** The name as lowercase words joined by hyphens, which an apostrophe does not split. */
    public static function slug(string $name): string
    {
        $words = preg_replace('/[\'\x{2019}]/u', '', mb_strtolower(trim($name)));
        $slug = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', (string) $words), '-');
        if (mb_strlen($slug) <= self::SLUG_MAX) {
            return $slug;
        }
        $cut = mb_substr($slug, 0, self::SLUG_MAX);
        $boundary = mb_strrpos($cut, '-');

        return $boundary === false ? $cut : mb_substr($cut, 0, $boundary);
    }
}
