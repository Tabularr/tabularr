<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * Finds a `LIMIT` clause that belongs to the statement itself rather than to a subquery.
 *
 * The single-row read helpers on {@see SqliteStatementRunner} own the `LIMIT`, so a caller
 * that writes one produces `... LIMIT 1 LIMIT 1` and the statement never prepares.
 * {@see SqliteStatementRunner::fetchOne()} refuses such SQL and
 * {@see \Tests\PHPStan\Rules\FetchOneMustNotIncludeLimitRule} reports it statically, both
 * from this one reading of the question.
 */
final class SqlLimitClause
{
    private const string WORD_START = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_';

    private const string WORD_BODY = self::WORD_START . '0123456789';

    /** The characters that end a run this walk can skip without reading it. */
    private const string SIGNIFICANT = self::WORD_START . "-/'\"`[()";

    /**
     * Whether $sql carries a `LIMIT` keyword at parenthesis depth 0.
     *
     * The statement is walked rather than pattern-matched, so a `LIMIT` nested in a
     * subquery, spelled inside a string literal, part of a longer identifier such as
     * `rate_limit`, quoted as an identifier, or sitting in a comment is not reported. In
     * SQLite's grammar a top-level `LIMIT` can only be the statement's final clause, so
     * depth 0 and trailing are one condition.
     */
    public static function hasTopLevel(string $sql): bool
    {
        // Most SQL never spells the word, and stripos() settles those in one pass. It
        // measured 1.0 us for a 41-character statement without it and 48 us for a
        // 130-character one carrying a LIMIT in a subquery, on PHP 8.5 CLI.
        if (stripos($sql, 'limit') === false) {
            return false;
        }

        $length = strlen($sql);
        $depth = 0;
        $i = 0;

        while ($i < $length) {
            // Whitespace, digits and operators start nothing this reads, so they are
            // jumped in one call rather than one loop pass each.
            $i += strcspn($sql, self::SIGNIFICANT, $i);
            if ($i >= $length) {
                break;
            }

            $char = $sql[$i];

            // -- line comment
            if ($char === '-') {
                if ($i + 1 < $length && $sql[$i + 1] === '-') {
                    $newline = strpos($sql, "
", $i);
                    $i = $newline === false ? $length : $newline + 1;
                    continue;
                }
                $i++;
                continue;
            }

            // /* block comment */
            if ($char === '/') {
                if ($i + 1 < $length && $sql[$i + 1] === '*') {
                    $end = strpos($sql, '*/', $i + 2);
                    $i = $end === false ? $length : $end + 2;
                    continue;
                }
                $i++;
                continue;
            }

            // String literals and quoted identifiers.
            $closing = match ($char) {
                "'", '"', '`' => $char,
                '[' => ']',
                default => null,
            };
            if ($closing !== null) {
                $i = self::skipQuoted($sql, $i, $char, $closing);
                continue;
            }

            if ($char === '(') {
                $depth++;
                $i++;
                continue;
            }

            if ($char === ')') {
                $depth--;
                $i++;
                continue;
            }

            // A bare word, read whole so `rate_limit` is not mistaken for `LIMIT`.
            $start = $i;
            $i += strspn($sql, self::WORD_BODY, $i);
            if ($depth === 0 && $i - $start === 5 && strcasecmp(substr($sql, $start, 5), 'LIMIT') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The index just past the quoted run starting at $start.
     *
     * A doubled quote inside a same-delimiter run is an escaped quote rather than the end of
     * the run. An unterminated run consumes the rest of the string rather than being
     * re-scanned as SQL.
     */
    private static function skipQuoted(string $sql, int $start, string $open, string $close): int
    {
        $length = strlen($sql);
        $i = $start + 1;

        while ($i < $length) {
            if ($sql[$i] !== $close) {
                $i++;
                continue;
            }

            if ($open === $close && $i + 1 < $length && $sql[$i + 1] === $close) {
                $i += 2;
                continue;
            }

            return $i + 1;
        }

        return $length;
    }
}
