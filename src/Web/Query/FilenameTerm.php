<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\LikePattern;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\TitleNormalizer;
use Normalizer;

/**
 * The spellings one typed word finds in a filename, for the search's list and the media table.
 *
 * SQLite's LIKE folds the letters A to Z alone, so a word with other letters is tried in each
 * letter case, in both Unicode forms, and without its Latin accents. A dot, an underscore, a dash,
 * or a space between two parts of a word matches any of them in the name, each on its own, so
 * `dts-hd.ma` finds `DTS-HD MA`. Such a word is a GLOB, with A to Z in either case. A plain word
 * is a LIKE, which compares faster. It finds no accented name, since that takes a conversion of
 * every stored name.
 */
final class FilenameTerm
{
    /** What release names put where a title has a space, and the space, as a GLOB class. */
    private const string SEPARATOR_CLASS = '[ ._-]';

    /** A separator between two letters or digits, as `5.1` and `Blade.Runner` hold. */
    private const string INNER_SEPARATOR = '/(?<=[\p{L}\p{N}])[._-](?=[\p{L}\p{N}])/u';

    /** Scripts whose words are often one or two characters long. */
    private const string WORD_PER_CHARACTER = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u';

    /** The most characters of a word that matches only the start of a name. */
    private const int START_ONLY_LENGTH = 2;

    private function __construct() {}

    /** The test that $column holds $term in one of its spellings. */
    public static function fragment(string $term, string $column, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $ors = [];
        $bindings = [];
        foreach (self::spellings($term) as $spelling) {
            $name = $allocator->next();
            $parts = self::parts($spelling);
            if (count($parts) === 1) {
                $ors[] = "{$column} LIKE {$name} ESCAPE '\\'";
                $bindings[$name] = [LikePattern::contains($spelling), SQLITE3_TEXT];
                continue;
            }
            $ors[] = "{$column} GLOB {$name}";
            $bindings[$name] = ['*' . implode(self::SEPARATOR_CLASS, array_map(self::globLiteral(...), $parts)) . '*', SQLITE3_TEXT];
        }

        return new SqlFragment(count($ors) === 1 ? $ors[0] : '(' . implode(' OR ', $ors) . ')', $bindings);
    }

    /**
     * For each spelling of $term, the query of the trigram index of the file names that finds every
     * name {@see fragment()} finds for it, and a few more, or null when a spelling has no part of three
     * characters, which the index cannot look up. A spelling's parts of three or more characters are
     * each a phrase, joined by AND, and its shorter parts are left to the LIKE or GLOB.
     *
     * The index folds the case of every letter, where LIKE and GLOB fold only A to Z, so it finds at
     * least the names they find, and the statement tests each name it finds with them again.
     *
     * @return non-empty-list<string>|null
     */
    public static function trigramQueries(string $term): ?array
    {
        if (!mb_check_encoding($term, 'UTF-8')) {
            return null;
        }
        $queries = [];
        foreach (self::spellings($term) as $spelling) {
            $phrases = [];
            foreach (self::parts($spelling) as $part) {
                if (mb_strlen($part, 'UTF-8') >= 3) {
                    $phrases[] = '"' . str_replace('"', '""', $part) . '"';
                }
            }
            if ($phrases === []) {
                return null;
            }
            $queries[] = implode(' AND ', $phrases);
        }

        return $queries;
    }

    /** A regular expression, with no delimiters, that finds $term in a name as {@see fragment()} does. */
    public static function pattern(string $term): string
    {
        $alternatives = [];
        foreach (self::spellings($term) as $spelling) {
            $alternatives[] = implode('[ ._\-]', array_map(static fn(string $part): string => preg_quote($part, '/'), self::parts($spelling)));
        }

        return implode('|', $alternatives);
    }

    /**
     * Every letter form of $term, none of which LIKE reads as another. A form whose parts are
     * joined by separators stands for every separator between them.
     *
     * @return non-empty-list<string>
     */
    public static function spellings(string $term): array
    {
        $spellings = [];
        foreach (self::letterForms($term) as $form) {
            $parts = self::parts($form);
            $spellings[strtolower(implode('.', $parts))] ??= $form;
        }

        return array_values($spellings);
    }

    /** Whether words this short match only the start of a name, because most names hold them. */
    public static function matchesStartOnly(string ...$terms): bool
    {
        return array_all($terms, static fn(string $term): bool => mb_strlen($term) <= self::START_ONLY_LENGTH
            && preg_match(self::WORD_PER_CHARACTER, $term) !== 1);
    }

    /**
     * The parts of a spelling between its inner separators, one part for a word with none.
     *
     * @return non-empty-list<string>
     */
    private static function parts(string $spelling): array
    {
        $parts = preg_split(self::INNER_SEPARATOR, $spelling);

        return is_array($parts) && $parts !== [] ? $parts : [$spelling];
    }

    /** $text as GLOB matches it literally, with each letter A to Z in either case. */
    private static function globLiteral(string $text): string
    {
        return (string) preg_replace_callback(
            '/[A-Za-z*?\[\]]/',
            static fn(array $match): string => ctype_alpha($match[0]) ? '[' . strtoupper($match[0]) . strtolower($match[0]) . ']' : '[' . $match[0] . ']',
            $text,
        );
    }

    /** @return non-empty-list<string> */
    private static function letterForms(string $term): array
    {
        if (mb_check_encoding($term, 'ASCII') || !mb_check_encoding($term, 'UTF-8')) {
            return [$term];
        }
        $forms = [$term];
        foreach ([$term, mb_strtolower($term), mb_strtoupper($term), mb_convert_case($term, MB_CASE_TITLE)] as $cased) {
            foreach ([Normalizer::FORM_C, Normalizer::FORM_D] as $form) {
                $normalized = Normalizer::normalize($cased, $form);
                if (is_string($normalized)) {
                    $forms[] = $normalized;
                }
            }
        }
        if (preg_match('/^[\p{Latin}\p{M}\P{L}]+$/u', $term) === 1) {
            $forms[] = TitleNormalizer::normalize($term);
        }

        return $forms;
    }
}
