<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use Closure;

/**
 * Finds the music notes that a code page without one turned into question marks, as in
 * `?if it told that i love`, and says what each becomes.
 *
 * A subtitle that passes through a code page with no music note, such as Windows-1252, gets a
 * literal question mark in place of every note, so its sung cues open, and often close, with
 * one. A question mark at the start of a line is also what a code page leaves of a Spanish `¿`
 * or of a capital letter with an accent, as in `?l` for `Él`, and a person may write one for
 * confusion, so {@see foundIn()} decides once for the whole subtitle, and the repair runs only on
 * a subtitle that shows the signs of lost notes. The fixer asks only for a subtitle that gets the
 * English repairs, which {@see RepairLanguageRule} decides, because English opens no question with
 * `¿` and starts no word with a lost capital letter.
 *
 * The signs are these. At least {@see MIN_OPENERS} lines open with a question mark before a word,
 * because a single one may be a typing slip. No cue holds a music note, in any of the forms that a
 * repair turns into one, because a subtitle that writes notes lost none. The signs are read from
 * the text before the clean, because the clean turns a lyric between `#` signs into one between
 * notes, and a subtitle may write some lyrics between `#` signs and lose the notes of others. No question mark stands
 * between two letters, as in `don?t`, because that subtitle lost its apostrophes or its letters as
 * well, and a question mark at the start of its lines may be a lost quotation mark.
 */
final class LostMusicNotes
{
    /** How many lines must open with a question mark before a word for the subtitle to count. */
    public const int MIN_OPENERS = 3;

    /** The tags that may open a line before its first character, an HTML tag or an ASS override. */
    private const string TAGS = '(?:<[^>]*>|\{[^}]*\})*';

    /** A line that opens with a question mark before a word, after its tags and a space at most. */
    private const string OPENER = '/^\h*' . self::TAGS . '\?\h?(?=\p{L})/mu';

    /**
     * A music note, or a form of one that a repair turns into one: a note that a wrong encoding
     * broke, a pilcrow, or a converter's note tag.
     */
    private const string NOTE = '/[♪♫♬¶]|â™|в™Є|<s m\/>/u';

    /** A question mark between two letters, as a lost apostrophe or a lost letter leaves one. */
    private const string INSIDE_WORD = '/\p{L}\?\p{L}/u';

    /**
     * Whether a subtitle shows the signs of lost notes.
     *
     * @param string $cueText the text of the subtitle's cues, one after another, as the file holds them before any clean
     */
    public static function foundIn(string $cueText): bool
    {
        if (preg_match(self::NOTE, $cueText) === 1 || preg_match(self::INSIDE_WORD, $cueText) === 1) {
            return false;
        }

        return (int) preg_match_all(self::OPENER, $cueText) >= self::MIN_OPENERS;
    }

    /**
     * The replacements that write a subtitle's lost notes as notes, in order, for a subtitle that
     * {@see foundIn()} accepts.
     *
     * A line made of two or more question marks alone is a line of notes, as `♪ ♪` is. A question
     * mark that opens a word, at the start of a line, after its tags, or after a space, opens a
     * lyric, as in `?if it told`. A question mark with a space before it and a space, a tag, or the
     * line's end after it closes a lyric, as in `dime a dozen ?` and `doing to me? ?`, which English
     * punctuation never writes. A line of a single question mark stays, because a person may write
     * it for confusion, and so does a question mark beside another or an exclamation mark, as in
     * `?!` or `??`.
     *
     * @return array<string, string|Closure(array<int, string>): string>
     */
    public static function replacements(): array
    {
        return [
            '/^(\h*' . self::TAGS . ')(\?(?:\h+\?)+)(?=\h*' . self::TAGS . '\h*$)/mu' => self::notesAlone(...),
            '/(?<![^\h>}\n])\?(?=\h?\p{L})/u' => '♪',
            '/(?<=\h)\?(?=\h|<|\{|$)/mu' => '♪',
        ];
    }

    /**
     * A line of question marks alone with each written as a note, its tags kept.
     *
     * @param array<int, string> $match the line's tags, then its question marks and the spaces between them
     */
    private static function notesAlone(array $match): string
    {
        return $match[1] . str_replace('?', '♪', $match[2]);
    }
}
