<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Keeps two words of a cue apart when only an override block or a tag stands between them, which
 * every text rule of the fixer passes its change through, as it passes it through
 * {@see HalfWrittenTags}.
 *
 * A player draws an override block, the codes of an override tag nothing closes, and a formatting
 * tag with no width, so the space beside such markup is all that parts the words around it, as in
 * `Hello{\an8} [laughs]` or `007{\4a&H00&}<i> 007`. A rule that removes that space, as the
 * restyle's spacing inside a tag or beside a block does where a space or the start of the row
 * stands on the markup's other side, would show the words joined, as `Hello[laughs]`. A change
 * that leaves more places where markup has a word on both sides and no space than the text held
 * leaves the text as it was. A mark that ends a word after the markup, as the period of
 * `Hello{\i1}.` does, and one that opens a word before it, as the parenthesis of `({\i1}laughs`
 * or the quotation mark of `{\an8}"<i>Hi` does, belong to the word beside them and part no words.
 */
final class WordsBesideMarkup
{
    /**
     * A run of markup a player draws with no width: override blocks, the codes of an override tag
     * nothing closes, which end at the first space, and italic, bold, underline, strikeout, and
     * font tags.
     */
    private const string MARKUP = '/(?:\{[^{}]*\}|\{\\\\[^\s{}]*|<\/?(?:font|[ibus])(?:\s[^<>]*)?>)+/iu';

    /**
     * Text that ends right before markup with a word: a letter, a digit, or the punctuation that
     * ends a word or a sentence, but not a line break code or a hard space, as `\N` is.
     */
    private const string WORD_BEFORE = '/(?<=[\p{L}\p{N}\p{M}.,!?;:)\]…])(?<!\\\\[Nnh])\z/u';

    /**
     * Text that starts right after markup with a word: a letter, a digit, an opening bracket, a
     * quotation mark, or a number written with a leading dot or an ellipsis, as `.45` and
     * `...3:30` are, but not a line break code or a hard space.
     */
    private const string WORD_AFTER = '/\A(?!\\\\[Nnh])(?:[\p{L}\p{N}(\["\'¿¡«“„]|\.+\d)/u';

    /**
     * The text after a rule's change, or the text before it when the change joins two words as
     * the class describes.
     */
    public static function keep(string $before, string $after): string
    {
        return $before === $after || self::joints($after) <= self::joints($before) ? $after : $before;
    }

    /** Whether a text ends with a word, as text right before markup reads it, which the brace repair asks too. */
    public static function wordEndsAt(string $text): bool
    {
        return preg_match(self::WORD_BEFORE, $text) === 1;
    }

    /** Whether a text starts with a word, as text right after markup reads it, which the brace repair asks too. */
    public static function wordStartsAt(string $text): bool
    {
        return preg_match(self::WORD_AFTER, $text) === 1;
    }

    /** How many runs of markup in a text stand between a word and a word, with no space beside them. */
    private static function joints(string $text): int
    {
        if (preg_match_all(self::MARKUP, $text, $runs, PREG_OFFSET_CAPTURE) < 1) {
            return 0;
        }
        $joints = 0;
        foreach ($runs[0] as [$markup, $at]) {
            if (
                self::wordEndsAt(substr($text, 0, $at))
                && self::wordStartsAt(substr($text, $at + strlen($markup)))
            ) {
                $joints++;
            }
        }

        return $joints;
    }
}
