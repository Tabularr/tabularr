<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

/**
 * A path pattern from the library-exclusion settings, compiled once into an anchored PCRE.
 *
 * The dialect is SQLite's `GLOB` operator:
 *
 *  - `*` matches any run of characters, including `/`
 *  - `?` matches exactly one character
 *  - `[abc]` matches one of the listed characters
 *  - `[a-z]` matches one character in the range
 *  - `[^abc]` matches one character not listed
 *  - everything else is literal
 *
 * A pattern is anchored at both ends and matches the whole path. Because `*` crosses `/`,
 * `*.nfo` still matches every `.nfo` anywhere and a pattern of star-slash-`Extras`-slash-star
 * matches anything under an `Extras` folder, so anchoring costs no expressiveness and removes
 * the question of whether a match was a substring or the whole path.
 *
 * It is a glob rather than a regex for three reasons specific to where the pattern runs:
 *
 * 1. It runs per file, on every scan, over every path of the library. A user-supplied regex can
 *    backtrack catastrophically, where `(a+)+$` against a long path is seconds per file and
 *    the only symptom is a scan that never finishes. A glob has no user-controlled
 *    quantifiers, so its compiled form is linear.
 * 2. It has to mean the same thing in PHP and in SQL. The Tier-B rules narrow the mediainfo
 *    gap-fill inside the query, or the excluded files stay in its candidate set and every
 *    scan re-selects them, which is the shape docs/LIBRARY_SCAN_CONTRACT.md forbids. SQLite
 *    has `GLOB` natively and no regex, so its own glob dialect is what makes one written rule
 *    enforceable on both sides.
 *    {@see \Tests\Unit\Library\Exclusions\GlobPatternSqliteEquivalenceTest} runs both
 *    engines over the same matrix and fails when they disagree.
 * 3. It is the vocabulary the use case speaks. `.gitignore`, rsync, Plex and Sonarr all
 *    exclude by glob.
 *
 * The per-run task option `--exclude-paths` accepts a raw regex through
 * {@see \App\Library\Exclusions\FileFilter::compilePatterns()}. That one is typed by whoever
 * launches the run and dies with it, and this one is persistent policy every future scan
 * inherits, which is why this one gets the guard rails.
 *
 * Failure is never fatal. {@see validate()} runs at save time, so a malformed pattern is
 * refused with a message while the user is looking at the field. {@see compile()} returns null
 * rather than throwing, so a pattern that reaches a scan from a hand-edited `app_settings` row
 * or a restored bundle is dropped with a warning instead of killing the run.
 */
final class GlobPattern
{
    /**
     * Compiles a glob into an anchored PCRE that is case-insensitive by lowercasing.
     *
     * The caller lowercases the subject and this lowercases the pattern. Both sides use
     * ASCII-only case folding, which PHP's `strtolower()` and SQLite's `lower()` agree on, and
     * that is what keeps the PHP and SQL verdicts identical.
     *
     * @return string|null The PCRE, or null when the pattern is malformed.
     */
    public static function compile(string $pattern): ?string
    {
        $pattern = trim($pattern);
        if ($pattern === '') {
            return null;
        }

        $pattern = strtolower($pattern);
        $length = strlen($pattern);
        $out = '';

        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];

            if ($char === '*') {
                $out .= '.*';
                continue;
            }

            if ($char === '?') {
                $out .= '.';
                continue;
            }

            if ($char !== '[') {
                $out .= preg_quote($char, '/');
                continue;
            }

            $class = self::compileCharacterClass($pattern, $i);
            if ($class === null) {
                return null;
            }
            [$compiledClass, $consumedTo] = $class;
            $out .= $compiledClass;
            $i = $consumedTo;
        }

        return '/^' . $out . '$/s';
    }

    /**
     * Whether a pattern is usable, and when it is not, why, worded for a settings field.
     *
     * @return string|null Null when the pattern is fine, otherwise the reason.
     */
    public static function validate(string $pattern): ?string
    {
        $trimmed = trim($pattern);
        if ($trimmed === '') {
            return 'Pattern is empty.';
        }

        if (self::compile($trimmed) === null) {
            return 'Unclosed "[". A character class must be closed with "]".';
        }

        return null;
    }

    /**
     * The form SQLite's `GLOB` operator consumes, for the Tier-B predicate that runs inside
     * the query. It is lowercased to pair with `lower(file_path)`, as {@see compile()}
     * lowercases before building its PCRE.
     */
    public static function toSqliteGlob(string $pattern): string
    {
        return strtolower(trim($pattern));
    }

    /**
     * Translates one `[...]` run into a PCRE character class.
     *
     * A `-` is emitted raw when it sits between two members, so ranges survive, and every
     * other member goes through `preg_quote()`. A leading `^` negates, as it does in SQLite.
     * A `!` does not negate, because SQLite does not treat it that way.
     *
     * @param int $start Index of the opening `[`.
     * @return array{0: string, 1: int}|null The class plus the index of the closing `]`, or
     *                                       null when the class is never closed.
     */
    private static function compileCharacterClass(string $pattern, int $start): ?array
    {
        $length = strlen($pattern);
        $i = $start + 1;
        $body = '';

        if ($i < $length && $pattern[$i] === '^') {
            $body .= '^';
            $i++;
        }

        // A `]` in the first member position is a literal `]`, as in SQLite and POSIX.
        if ($i < $length && $pattern[$i] === ']') {
            $body .= '\\]';
            $i++;
        }

        $closed = false;
        for (; $i < $length; $i++) {
            $char = $pattern[$i];
            if ($char === ']') {
                $closed = true;
                break;
            }

            $body .= $char === '-' ? '-' : preg_quote($char, '/');
        }

        if (!$closed || $body === '' || $body === '^') {
            return null;
        }

        return ['[' . $body . ']', $i];
    }
}
