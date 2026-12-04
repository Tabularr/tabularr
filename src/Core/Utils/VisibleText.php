<?php

declare(strict_types=1);

namespace App\Core\Utils;

/** Text a person reads, without the characters that do not show or that reverse its order. */
final class VisibleText
{
    /** Letters and symbols that draw nothing: the Hangul fillers and the blank Braille cell. */
    private const string BLANK_LETTERS = '\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}';

    /** Format characters no single visible character needs. Joiners and emoji tags are needed. */
    private const string HIDDEN = '\p{Cc}\x{00AD}\x{061C}\x{180E}\x{200B}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2060}-\x{206F}\x{FEFF}';

    /** Format characters clean() leaves: the joiners, the tags of a flag, and the signs that show. */
    private const string SHOWN_FORMAT = '(?:[\x{200C}\x{200D}\x{0600}-\x{0605}\x{06DD}\x{070F}\x{08E2}\x{110BD}\x{110CD}]|\x{1F3F4}[\x{E0020}-\x{E007F}]+)';

    /** The signs that join two Indic letters into one character. */
    private const string CONJUNCT = '[\x{094D}\x{09CD}\x{0ACD}\x{0B4D}\x{0C4D}\x{0D4D}]';

    /**
     * The viramas of the Indic scripts, after which a joiner or a non-joiner says how the letter
     * before it is drawn, also at the end of a word.
     */
    private const string VIRAMA = '[\x{094D}\x{09CD}\x{0A4D}\x{0ACD}\x{0B4D}\x{0BCD}\x{0C4D}\x{0CCD}\x{0D4D}\x{0DCA}]';

    /** Bytes of the longest emoji, with room. A family of four with skin tones takes 41. */
    private const int CHARACTER_BYTES = 64;

    private function __construct() {}

    /**
     * The text with each byte that is not UTF-8 as U+FFFD, the same mark a browser shows.
     *
     * A file name on Linux can hold any bytes, so this is for text that is shown or sent as
     * text. A path that names a file is never passed through it, because U+FFFD names another.
     */
    public static function validUtf8(string $text): string
    {
        return InvalidUtf8::replace($text, static fn(int $byte): string => "\u{FFFD}");
    }

    /**
     * The text with its line breaks as spaces, and without control, format, and blank characters.
     *
     * A joiner stays between two visible characters, where it makes one emoji of several or joins
     * letters, and after a virama, where it shapes the letter before it. The tags of a flag stay
     * too. Text that is not UTF-8 is ''. Cleaning a cleaned
     * text changes nothing, so a text that is saved, exported, and imported stays the same.
     */
    public static function clean(string $text): string
    {
        $text = preg_replace('/[\t\n\v\f\r\x{0085}\p{Zl}\p{Zp}]+/u', ' ', $text) ?? '';
        $text = preg_replace('/' . self::SHOWN_FORMAT . '(*SKIP)(*FAIL)|[\p{Cc}\p{Cf}]|[' . self::BLANK_LETTERS . ']/u', '', $text) ?? '';
        // A joiner is no neighbor to another joiner, because a run that ends at a space would otherwise
        // keep one joiner that the next cleaning finds beside the space and takes. A joiner after a
        // virama stays at the end of a word too, because there it changes the letter: Malayalam writes
        // a chillu that way, and Telugu and Devanagari a visible virama.
        $text = preg_replace(
            '/(?<=[^\s\x{200C}\x{200D}])([\x{200C}\x{200D}])[\x{200C}\x{200D}]*+(?=[^\s\x{200C}\x{200D}])|(?<=' . self::VIRAMA . ')([\x{200C}\x{200D}])[\x{200C}\x{200D}]*+|[\x{200C}\x{200D}]/u',
            '$1$2',
            $text,
        ) ?? '';

        return preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $text) ?? '';
    }

    /**
     * The text with at most three marks on a character, because more draw over the lines around it. Text that is
     * not UTF-8 is ''.
     *
     * A joiner at the end of a word after the marks that are cut goes with them unless the third mark that stays is a
     * virama, because only a virama keeps a joiner there, so {@see clean()} would take it the next time.
     */
    public static function withoutStackedMarks(string $text): string
    {
        return preg_replace_callback(
            '/(\p{M}{3})\p{M}+([\x{200C}\x{200D}]++(?![^\s\x{200C}\x{200D}]))?/u',
            static fn(array $cut): string => $cut[1] . (preg_match('/' . self::VIRAMA . '$/u', $cut[1]) === 1 ? $cut[2] ?? '' : ''),
            $text,
        ) ?? '';
    }

    /** Whether {@see clean()} takes more from the text than its ends. */
    public static function hidesCharacters(string $text): bool
    {
        return self::clean($text) !== (preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $text) ?? '');
    }

    /**
     * Whether the text is one visible character, an emoji of several code points included.
     *
     * A character under more than three combining marks is refused, because the marks draw over
     * the rows around it.
     */
    public static function isOneCharacter(string $text): bool
    {
        return strlen($text) <= self::CHARACTER_BYTES
            && preg_match('/^\X(?:(?:(?<=' . self::CONJUNCT . ')|(?<=' . self::CONJUNCT . '\x{200D}))\X)*$/Du', $text) === 1
            && preg_match('/[\p{L}\p{N}\p{P}\p{S}]/u', $text) === 1
            && preg_match('/[' . self::HIDDEN . self::BLANK_LETTERS . ']/u', $text) !== 1
            && preg_match('/\p{M}{4}/u', $text) !== 1;
    }
}
