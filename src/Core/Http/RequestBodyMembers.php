<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Counts the members of the largest object in a body before any of it is decoded.
 *
 * PHP finds a member by its key, and the keys that share a slot are looked through one by one. A
 * caller can choose keys that all share one, and decoding such an object takes time that grows
 * with the square of its members, which `json_decode()` cannot be stopped in. So a body whose
 * largest object is past a limit is not decoded. docs/SECURITY.md "Request bodies" holds the rule.
 *
 * The count is an upper bound for every body `json_decode()` reads members from. A colon inside
 * a string is no member, and a body that stops being JSON stops being decoded at that point.
 */
final class RequestBodyMembers
{
    /** `json_decode()` reads no deeper than this, so nothing past it is counted. */
    private const int MAX_DEPTH = 512;

    /** Whether one object of the body, read as JSON, has more than `$limit` members. */
    public static function jsonExceeds(string $raw, int $limit): bool
    {
        // No object can have more members than the body has colons, which is counted at once.
        if (substr_count($raw, ':') <= $limit) {
            return false;
        }

        /** @var list<int> $open The members counted so far in each object that is open. */
        $open = [];
        $depth = 0;
        $end = strlen($raw);
        for ($at = 0; $at < $end; $at++) {
            $at += strcspn($raw, '"{}:', $at);
            if ($at >= $end) {
                break;
            }
            switch ($raw[$at]) {
                case '"':
                    $at = self::endOfString($raw, $at);
                    break;
                case '{':
                    if ($depth === self::MAX_DEPTH) {
                        return false;
                    }
                    $open[$depth++] = 0;
                    break;
                case '}':
                    $depth = max(0, $depth - 1);
                    break;
                default:
                    if ($depth > 0 && ++$open[$depth - 1] > $limit) {
                        return true;
                    }
            }
        }

        return false;
    }

    /** Whether the body, read as a form, has more than `$limit` fields. Only a pair with `=` is one. */
    public static function formExceeds(string $raw, int $limit): bool
    {
        return min(substr_count($raw, '&') + 1, substr_count($raw, '=')) > $limit;
    }

    /**
     * Where the string that opens at `$at` closes, or the end of the body when it never does. A
     * quotation mark after an odd number of backslashes is part of the string.
     */
    private static function endOfString(string $raw, int $at): int
    {
        $end = strlen($raw);
        for ($close = $at + 1; $close < $end; $close++) {
            $close += strcspn($raw, '"\\', $close);
            if ($close >= $end || $raw[$close] === '"') {
                return $close;
            }
            // The character after a backslash is the string's, whatever it is.
            $close++;
        }

        return $end;
    }
}
