<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * The text a person types to narrow a list of titles, which keeps a title when each word of the
 * text is held by its name, its year, or its folder name, with ASCII letters matched in either case.
 *
 * Each word is matched on its own, so "little tragedies 1980" keeps Little Tragedies (1980) because
 * "little" and "tragedies" are in its name and "1980" is its year, while the whole text is in none
 * of the three. Metadata Matches narrows each of its views with it, so every repository that lists
 * those titles adds {@see self::condition()} on its `media_titles` row and every view reads the
 * same three values the same way. The folder name is the last segment of `title_path`, which is
 * the folder a row shows, so a word such as "media" does not match every title by its library's
 * path. Each word is bound as one LIKE pattern with LIKE's own wildcards escaped, so a percent
 * sign, an underscore, or a backslash in a word matches itself.
 */
final readonly class TitleSearch
{
    /** The longest text kept, because a longer one names no title and only costs the scan. */
    public const int MAX_LENGTH = 200;

    /** The most words matched, because each adds three tests to every row and ten name any title. */
    public const int MAX_WORDS = 10;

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
     * parent's path, and `substr()` takes the rest. A Windows path's backslashes read as slashes
     * first, and a trailing slash is dropped. The whole path is tested first, because the folder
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
        $path = "replace(rtrim({$alias}.title_path, '/\\'), '\\', '/')";
        $folder = "substr({$path}, length(rtrim({$path}, replace({$path}, '/', ''))) + 1)";
        $conditions = [];
        foreach ($this->words as $index => $word) {
            $name = $placeholder . '_w' . $index;
            $conditions[] = [
                'condition' => new SqlFragment(
                    "({$alias}.title LIKE {$name} ESCAPE '\\'"
                    . " OR CAST({$alias}.release_year AS TEXT) LIKE {$name} ESCAPE '\\'"
                    . " OR ({$alias}.title_path LIKE {$name} ESCAPE '\\' AND {$folder} LIKE {$name} ESCAPE '\\'))",
                    [$name => [self::pattern($word), SQLITE3_TEXT]],
                ),
                'placeholder' => $name,
            ];
        }

        return $conditions;
    }
}
