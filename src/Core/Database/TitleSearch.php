<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * The text a person types to narrow a list of titles, which keeps a title when each word of the
 * text is held by its name, its year, or its folder name, with ASCII letters matched in either case,
 * or when the word is an ID the title holds.
 *
 * Each word is matched on its own, so "little tragedies 1980" keeps Little Tragedies (1980) because
 * "little" and "tragedies" are in its name and "1980" is its year, while the whole text is in none
 * of the three. Metadata Matches narrows each of its views with it, so every repository that lists
 * those titles adds {@see self::condition()} on its `media_titles` row and every view reads the
 * same three values the same way. The folder name is the last segment of `title_path`, which is
 * the folder a row shows, so a word such as "media" does not match every title by its library's
 * path. Each word is bound as one LIKE pattern with LIKE's own wildcards escaped, so a percent
 * sign, an underscore, or a backslash in a word matches itself.
 *
 * A word that reads as an ID also keeps the titles that hold it, so a link can open a view with one
 * title found, and a person can paste an ID from a provider's page. A word of digits is a TMDB or a
 * TheTVDB ID, `tmdb-1399` or `tvdb-121361` names the site, as a folder name such as
 * `Show (2011) {tmdb-1399}` does, and `tt0944947` or `imdb-tt0944947` is an IMDb ID. Brackets and
 * braces around a word are left out, and `tmdbid-`, `tmdb:`, and `tmdb://` read as `tmdb-` does. A
 * word of 24 hexadecimal digits is the ID of a TMDB episode group, which keeps the series whose
 * stored episode orders hold it. A title holds an ID in its own row of `media_titles` or in a
 * provider's row of `metadataprovider_titles`, which keeps the IDs that provider's record names, so
 * a title whose sources disagree is found by each of them.
 */
final readonly class TitleSearch
{
    /** The longest text kept, because a longer one names no title and only costs the scan. */
    public const int MAX_LENGTH = 200;

    /** The most words matched, because each adds three tests to every row and ten name any title. */
    public const int MAX_WORDS = 10;

    /** The most digits an ID has, which keeps every ID within an SQLite integer. */
    private const int MAX_ID_DIGITS = 12;

    /** @param non-empty-list<string> $words */
    private function __construct(public string $text, public array $words) {}

    /** The search for a typed text, or null when the text is blank and narrows nothing. */
    public static function of(string $typed): ?self
    {
        $text = mb_substr(trim($typed), 0, self::MAX_LENGTH);
        $words = array_slice(array_values(array_unique(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [])), 0, self::MAX_WORDS);

        return $words === [] ? null : new self($text, $words);
    }

    /** The LIKE pattern that holds a word anywhere, with `\`, `%`, and `_` escaped by `\`. */
    public static function pattern(string $word): string
    {
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
    }

    /**
     * The condition that the `media_titles` row `$alias` holds each word in its name, its year,
     * or its folder name, with the pattern of each word bound to a placeholder of its own made
     * from `$placeholder`, such as `:search_w1` for the second word.
     *
     * The folder name is what follows the path's last slash. SQLite has no function for it, so
     * `rtrim()` strips every character but the slash from the path's end, which leaves the
     * parent's path, and `substr()` takes the rest, after a trailing slash is dropped. The
     * backslashes of a Windows-form path, rooted at a drive letter or a `\\` share, read as
     * slashes first, as {@see \App\Core\Utils\PathNormalizer::toUnix()} reads them, and any
     * other path keeps its backslashes, because a Linux or macOS folder may hold one in its
     * name. The whole path is tested first, because the folder
     * name is part of it and building the name costs far more than the test, so the name is built
     * only for the few paths that hold the word. Over the 69,556 titles of a large library, that
     * brought a search of a Missing view from 150 to 195 ms down to 21 to 35 ms, which is no
     * slower than the view without a search.
     */
    public function condition(string $alias, string $placeholder): SqlFragment
    {
        $tests = [];
        $bindings = [];
        foreach ($this->wordConditions($alias, $placeholder) as $word) {
            $tests[] = $word['condition']->sql;
            $bindings += $word['condition']->bindings;
        }

        return new SqlFragment('(' . implode(' AND ', $tests) . ')', $bindings);
    }

    /**
     * The condition of each word on its own, with the placeholder its pattern is bound to, for a
     * query that also lets another column hold a word, such as the name a server gives a show.
     *
     * @return list<array{condition: SqlFragment, placeholder: string}>
     */
    public function wordConditions(string $alias, string $placeholder): array
    {
        $path = "CASE WHEN substr({$alias}.title_path, 2, 1) = ':' OR substr({$alias}.title_path, 1, 2) = '\\\\' THEN replace(rtrim({$alias}.title_path, '/\\'), '\\', '/') ELSE rtrim({$alias}.title_path, '/') END";
        $folder = "substr({$path}, length(rtrim({$path}, replace({$path}, '/', ''))) + 1)";
        $conditions = [];
        foreach ($this->words as $index => $word) {
            $name = $placeholder . '_w' . $index;
            $ids = self::idsOf($word, $alias, $name);
            $conditions[] = [
                'condition' => new SqlFragment(
                    "({$alias}.title LIKE {$name} ESCAPE '\\'"
                    . " OR CAST({$alias}.release_year AS TEXT) LIKE {$name} ESCAPE '\\'"
                    . " OR ({$alias}.title_path LIKE {$name} ESCAPE '\\' AND {$folder} LIKE {$name} ESCAPE '\\')"
                    . ($ids === null ? '' : ' OR ' . $ids->sql) . ')',
                    [$name => [self::pattern($word), SQLITE3_TEXT]] + ($ids === null ? [] : $ids->bindings),
                ),
                'placeholder' => $name,
            ];
        }

        return $conditions;
    }

    /**
     * The IDs a word names, in the class docblock's forms, as the sites they belong to.
     *
     * @return array{tmdb?: int, tvdb?: int, imdb?: string, group?: string}
     */
    private static function idsIn(string $word): array
    {
        $bare = trim($word, '[](){}');
        $digits = '(\d{1,' . self::MAX_ID_DIGITS . '})';
        if (preg_match('/^' . $digits . '$/', $bare, $match) === 1) {
            return ['tmdb' => (int) $match[1], 'tvdb' => (int) $match[1]];
        }
        if (preg_match('/^(tmdb|tvdb)(?:id)?(?:-|:|=|:\/\/)?' . $digits . '$/i', $bare, $match) === 1) {
            return strtolower($match[1]) === 'tmdb' ? ['tmdb' => (int) $match[2]] : ['tvdb' => (int) $match[2]];
        }
        if (preg_match('/^(?:imdb(?:id)?(?:-|:|=|:\/\/)?)?(tt\d{1,' . self::MAX_ID_DIGITS . '})$/i', $bare, $match) === 1) {
            return ['imdb' => strtolower($match[1])];
        }
        if (preg_match('/^[0-9a-f]{24}$/i', $bare) === 1) {
            return ['group' => strtolower($bare)];
        }

        return [];
    }

    /**
     * The test that the title `$alias` holds an ID the word names, or null for a word that names
     * none. Each subquery names no column of the outer row, so SQLite reads it once for the whole
     * query rather than once for each title.
     */
    private static function idsOf(string $word, string $alias, string $name): ?SqlFragment
    {
        $ids = self::idsIn($word);
        $own = [];
        $provider = [];
        $bindings = [];
        foreach (['tmdb', 'tvdb', 'imdb'] as $site) {
            if (!isset($ids[$site])) {
                continue;
            }
            $bound = $name . '_' . $site;
            $own[] = "{$alias}.{$site}_id = {$bound}";
            $provider[] = "{$site}_id = {$bound}";
            $bindings[$bound] = [$ids[$site], is_int($ids[$site]) ? SQLITE3_INTEGER : SQLITE3_TEXT];
        }
        $tests = $own;
        if ($provider !== []) {
            $tests[] = "{$alias}.id IN (SELECT media_title_id FROM metadataprovider_titles WHERE " . implode(' OR ', $provider) . ')';
        }
        if (isset($ids['group'])) {
            $bound = $name . '_group';
            $tests[] = "{$alias}.id IN (SELECT media_title_id FROM metadataprovider_episode_orders WHERE order_id = {$bound})";
            $bindings[$bound] = [$ids['group'], SQLITE3_TEXT];
        }

        return $tests === [] ? null : new SqlFragment(implode(' OR ', $tests), $bindings);
    }
}
