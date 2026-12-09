<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Keeps the brackets and parentheses of a cue paired as its source pairs them, which every text
 * rule of the fixer passes its change through.
 *
 * A closing bracket closes the last opening bracket before it that nothing closed yet, and a
 * bracket that nothing pairs is open or unopened. A rule may take a bracket away, as one that
 * removes a doubled bracket does, but a change that leaves more brackets open or unopened than the
 * source left, while it adds none, would turn a closed sound description into an open one, so the
 * rule leaves the text as it was. A rule that adds a closing bracket to close one the source left
 * open, or an opening one to open one the source left unopened, is refused too, because balancing
 * a bracket that may open in one cue and close in a later one is the restyle's choice and not a
 * repair. A rule that adds a bracket without pairing it, as one that turns italics into brackets
 * does, changes what it pairs with nothing and passes.
 */
final class BracketBalance
{
    /** Each opening symbol the guard pairs, with its closing one. */
    private const array PAIRS = ['[' => ']', '(' => ')'];

    /**
     * The text after a rule's change, or the text before it when the change breaks a pair as the
     * class describes.
     */
    public static function keep(string $before, string $after): string
    {
        return $before === $after || self::keeps($before, $after) ? $after : $before;
    }

    /** Whether a change from one text to another keeps every pair as the class describes. */
    public static function keeps(string $before, string $after): bool
    {
        foreach (self::PAIRS as $open => $close) {
            $was = self::count($before, $open, $close);
            $is = self::count($after, $open, $close);
            $added = $is['opens'] > $was['opens'] || $is['closes'] > $was['closes'];
            if (!$added && ($is['open'] > $was['open'] || $is['unopened'] > $was['unopened'])) {
                return false;
            }
            if ($is['closes'] > $was['closes'] && $is['open'] < $was['open']) {
                return false;
            }
            if ($is['opens'] > $was['opens'] && $is['unopened'] < $was['unopened']) {
                return false;
            }
        }

        return true;
    }

    /**
     * How many opening brackets that nothing closes come before the end of `$text`, which is how
     * many a closing bracket written next would close.
     */
    public static function openAtEnd(string $text, string $open, string $close): int
    {
        return self::count($text, $open, $close)['open'];
    }

    /**
     * How many closing brackets that nothing opened `$text` holds, which is how many an opening
     * bracket written just before it would open.
     */
    public static function unopenedIn(string $text, string $open, string $close): int
    {
        return self::count($text, $open, $close)['unopened'];
    }

    /**
     * The opening and closing symbols of one pair in a text, and how many of each nothing pairs.
     *
     * @return array{opens: int, closes: int, open: int, unopened: int}
     */
    private static function count(string $text, string $open, string $close): array
    {
        $opens = 0;
        $closes = 0;
        $depth = 0;
        $unopened = 0;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            if ($text[$i] === $open) {
                $opens++;
                $depth++;
            } elseif ($text[$i] === $close) {
                $closes++;
                if ($depth > 0) {
                    $depth--;
                } else {
                    $unopened++;
                }
            }
        }

        return ['opens' => $opens, 'closes' => $closes, 'open' => $depth, 'unopened' => $unopened];
    }
}
