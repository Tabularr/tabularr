<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\VisibleText;

/**
 * A file name as the task monitor shows it: one string, with what a rename removed and
 * added marked in place, split into a head and a tail that the row shows side by side.
 *
 * A Sonarr name runs to 140 characters, and cutting it at the end hides the episode title,
 * which is the part that tells two files apart. The head is the title, the episode number
 * and the quality tags. The tail is the last ` - ` segment, or, on a renamed file, everything
 * from the bracketed group or segment that holds the first change, so the change starts the
 * tail and is never the part that is cut. Each part keeps its own width up to half the row,
 * and a part wider than its share ends in an ellipsis, so a tail wider than the row is cut
 * at its end rather than pushing the head out of it.
 */
final readonly class FileNameDiff
{
    public const string SAME = 'same';
    public const string REMOVED = 'removed';
    public const string ADDED = 'added';

    /**
     * A tail longer than this is not split off, because it would hold most of the name, and
     * the name is then cut at its end like any other text.
     */
    public const int MAX_TAIL_CHARACTERS = 90;

    /**
     * The runs of one name, or of a rename merged into one sequence, as text that is shown.
     *
     * @return list<array{kind: string, text: string}>
     */
    public static function segments(string $old, string $new = ''): array
    {
        $old = VisibleText::validUtf8($old);
        $new = VisibleText::validUtf8($new);
        if ($new === '' || $new === $old) {
            return $old === '' ? [] : [['kind' => self::SAME, 'text' => $old]];
        }

        $a = self::tokenize($old);
        $b = self::tokenize($new);
        $la = count($a);
        $lb = count($b);

        // Longest common subsequence over tokens, so a rename reads as whole words kept,
        // removed and added rather than as scattered characters.
        $dp = array_fill(0, $la + 1, array_fill(0, $lb + 1, 0));
        for ($i = $la - 1; $i >= 0; $i--) {
            for ($j = $lb - 1; $j >= 0; $j--) {
                $dp[$i][$j] = $a[$i] === $b[$j]
                    ? $dp[$i + 1][$j + 1] + 1
                    : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
            }
        }

        $segments = [];
        $i = 0;
        $j = 0;
        while ($i < $la || $j < $lb) {
            if ($i < $la && $j < $lb && $a[$i] === $b[$j]) {
                self::append($segments, self::SAME, $a[$i]);
                $i++;
                $j++;
            } elseif ($j < $lb && ($i === $la || $dp[$i][$j + 1] >= $dp[$i + 1][$j])) {
                self::append($segments, self::ADDED, $b[$j]);
                $j++;
            } else {
                self::append($segments, self::REMOVED, $a[$i]);
                $i++;
            }
        }

        return self::removalsFirst(self::separatorsLead($segments));
    }

    /**
     * Splits the runs into the head, which may be cut, and the tail, which is always shown.
     *
     * @param list<array{kind: string, text: string}> $segments
     * @return array{head: list<array{kind: string, text: string}>, tail: list<array{kind: string, text: string}>}
     */
    public static function split(array $segments): array
    {
        $text = implode('', array_map(static fn(array $s): string => $s['text'], $segments));
        $boundary = self::tailStart($segments, $text);
        if ($boundary === null || $boundary <= 0 || mb_strlen($text) - $boundary > self::MAX_TAIL_CHARACTERS) {
            return ['head' => $segments, 'tail' => []];
        }

        $head = [];
        $tail = [];
        $offset = 0;
        foreach ($segments as $segment) {
            $length = mb_strlen($segment['text']);
            if ($offset + $length <= $boundary) {
                $head[] = $segment;
            } elseif ($offset >= $boundary) {
                $tail[] = $segment;
            } else {
                $cut = $boundary - $offset;
                $head[] = ['kind' => $segment['kind'], 'text' => mb_substr($segment['text'], 0, $cut)];
                $tail[] = ['kind' => $segment['kind'], 'text' => mb_substr($segment['text'], $cut)];
            }
            $offset += $length;
        }

        return ['head' => $head, 'tail' => $tail];
    }

    /**
     * Where the tail starts, in characters, or null when the name has no place to split.
     *
     * @param list<array{kind: string, text: string}> $segments
     */
    private static function tailStart(array $segments, string $text): ?int
    {
        $firstChange = null;
        $offset = 0;
        foreach ($segments as $segment) {
            if ($segment['kind'] !== self::SAME) {
                $firstChange = $offset;
                break;
            }
            $offset += mb_strlen($segment['text']);
        }

        if ($firstChange !== null) {
            // Back up to the bracketed group or ` - ` segment the change sits in, so it is
            // read with the words around it.
            $before = mb_substr($text, 0, $firstChange);
            $bracket = mb_strrpos($before, '[');
            $closed = mb_strrpos($before, ']');
            $dash = mb_strrpos($before, ' - ');
            $candidates = [];
            if ($bracket !== false && ($closed === false || $closed < $bracket)) {
                $candidates[] = $bracket;
            }
            if ($dash !== false) {
                $candidates[] = $dash;
            }
            return $candidates === [] ? $firstChange : max($candidates);
        }

        $dash = mb_strrpos($text, ' - ');

        return $dash === false ? null : $dash;
    }

    /**
     * Alphanumeric runs and single other characters, so "CMv9.mkv" is CMv, 9, ., mkv.
     *
     * @return list<string>
     */
    private static function tokenize(string $s): array
    {
        preg_match_all('/[\p{L}\p{N}]+|[^\p{L}\p{N}]/u', $s, $m);

        return $m[0];
    }

    /**
     * Adds a token, joining it to the previous run of the same kind.
     *
     * @param list<array{kind: string, text: string}> $segments
     */
    private static function append(array &$segments, string $kind, string $text): void
    {
        $last = count($segments) - 1;
        if ($last >= 0 && $segments[$last]['kind'] === $kind) {
            $segments[$last]['text'] .= $text;
            return;
        }
        $segments[] = ['kind' => $kind, 'text' => $text];
    }

    /**
     * Slides a lone change so it starts with its separator rather than ending with one.
     *
     * Both "Show.S02E06." + "en." + "srt" and "Show.S02E06" + ".en" + ".srt" are the same
     * diff, and only the second reads as adding ".en". A run between two kept runs slides
     * left while the kept run before it ends in the separator the change ends in.
     *
     * @param list<array{kind: string, text: string}> $segments
     * @return list<array{kind: string, text: string}>
     */
    private static function separatorsLead(array $segments): array
    {
        $count = count($segments);
        for ($k = 1; $k < $count - 1; $k++) {
            $prev = $segments[$k - 1];
            $change = $segments[$k];
            $next = $segments[$k + 1];
            if ($prev['kind'] !== self::SAME || $next['kind'] !== self::SAME || $change['kind'] === self::SAME) {
                continue;
            }
            $last = mb_substr($change['text'], -1);
            if ($last === '' || preg_match('/[\p{L}\p{N}]/u', $last) === 1 || mb_substr($prev['text'], -1) !== $last) {
                continue;
            }
            $segments[$k - 1] = ['kind' => self::SAME, 'text' => mb_substr($prev['text'], 0, -1)];
            $segments[$k] = ['kind' => $change['kind'], 'text' => $last . mb_substr($change['text'], 0, -1)];
            $segments[$k + 1] = ['kind' => self::SAME, 'text' => $last . $next['text']];
        }

        return array_values(array_filter($segments, static fn(array $s): bool => $s['text'] !== ''));
    }

    /**
     * Puts each removal before the addition that replaces it, so "eng" struck through
     * reads before the "en" that took its place.
     *
     * @param list<array{kind: string, text: string}> $segments
     * @return list<array{kind: string, text: string}>
     */
    private static function removalsFirst(array $segments): array
    {
        $count = count($segments);
        for ($k = 0; $k < $count - 1; $k++) {
            if ($segments[$k]['kind'] === self::ADDED && $segments[$k + 1]['kind'] === self::REMOVED) {
                [$segments[$k], $segments[$k + 1]] = [$segments[$k + 1], $segments[$k]];
            }
        }

        return $segments;
    }
}
