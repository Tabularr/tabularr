<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Fixing\OcrMisreadings;

/**
 * The repairs Tabularr makes to what Tesseract read from a picture subtitle.
 *
 * Each repair of a language that changes no correct typed text is in {@see OcrMisreadings}, which
 * Fix Subtitles' Repair Text Errors makes from the same list, so the two never repair differently.
 * The repairs here are the OCR task's alone. English text takes those of {@see ENGLISH}, which
 * change correct typed lines, such as Formula 1 and the slang fo sho, so only text read from a
 * picture gets them. Italian text takes the repair of Io, which Tesseract reads as lo, French text
 * the repairs of Il read as two bars and of a speaker's star read as x, and Greek text is made
 * monotonic, because Tesseract writes polytonic marks modern Greek does not use. Text of every
 * language takes the repairs of the music note, because Tesseract has no music note in any model
 * and reads one as another sign whatever the language, and of the dialogue dash read as an equals
 * sign, and text of a language with no list of {@see OcrMisreadings} takes that class's repair of
 * No read as a backslash and a bracket, which no typed line of the other eight languages was
 * measured for, because no such lines are kept. Each repair was kept only where it changed
 * no cue that was already right on the cues it was tuned on. The repairs of the music note, of
 * French, and of a DVB dash also change no line of 400,000 typed subtitle lines of each of the
 * twelve languages Tabularr installs a model for, whole or wrapped into two lines.
 */
final class OcrRepairs
{
    /**
     * The repairs of the music note, which opens or closes a lyric line. >, », or D> at the start of
     * a line, after its dialogue dash if it has one and before a letter or a quote, becomes ♪, and
     * so does J, >, », or D at the end of a line that starts with one. A J at the start of a line is
     * a note only when the line also ends with a note sign, because a line of French, Italian, or
     * Portuguese starts with a J that is a word or part of one, such as J'aime, but English reads it
     * as a note either way, as {@see ENGLISH_MUSIC_NOTE} says. A » that ends a line
     * which starts with no note stays, because French closes a quote with it. A line that starts
     * with one of the other signs or letters Tesseract reads a note as, such as +, 0, N, X, or JS,
     * before a capital or a quote, and ends with another, such as », O, U, or QD, has both made
     * notes, because a written line does not start and end that way. An asterisk is not one of
     * those signs, because hard of hearing subtitles in German write a sound between two
     * asterisks, such as the ringing of a telephone, and Tesseract read no note of the measured
     * subtitles as an asterisk.
     *
     * @var array<non-empty-string, string>
     */
    public const array MUSIC_NOTE = [
        '/^(-?)\h?J\h+(?=[\p{L}"\'“])(.+?)\h+(?:J|>|»|D|♪)$/mu' => '$1♪ $2 ♪',
        '/^(-?)\h?(?:>|»|D>)\h+(?=[\p{L}"\'“])/mu' => '$1♪ ',
        '/^(-?♪ .*?)\h+(?:J|>|»|D)$/mu' => '$1 ♪',
        '/^(-?)\h?(?:JS|QD|>»|[+»>)(,NXDÙJ03])\h+(?=[\p{Lu}"\'“])(.+?)\h+(?:QD|JS|\+»|7!|[+»>)(NXDOUJ035])$/mu' => '$1♪ $2 ♪',
    ];

    /**
     * The repair of a note read as J at the start of an English line, before a letter or a quote,
     * which is made whether or not the line ends with a note, because Tesseract misreads the
     * closing note of a lyric line as J;, =, or &, or reads none: on 54 English Blu-ray titles read
     * on 2026-12-18, the 51 lines that open with a J before a word and end with no note sign the
     * shared rule takes were all lyric lines, whose pictures open with a note. No line of 400,000
     * typed English lines, whole or wrapped, starts with a J standing alone before a word. It comes before
     * {@see MUSIC_NOTE}, which then makes a J, >, », or D that ends the line a note too, and both run
     * again after the English letter repairs, because a J before an I read as | or 1, as in J | was,
     * stands before a letter only once the I is repaired.
     *
     * @var array<non-empty-string, string>
     */
    public const array ENGLISH_MUSIC_NOTE = [
        '/^(-?)\h?J\h+(?=[\p{L}"\'“])/mu' => '$1♪ ',
    ];

    /**
     * The repair of Italian text: Io, the word for I, read as lo at the start of a cue, after a
     * dialogue dash, or after the end of a sentence, where the word lo would be written Lo.
     *
     * @var array<non-empty-string, string>
     */
    public const array ITALIAN = [
        '/(?:\A|(?<=^-)|(?<=^- )|(?<=[^.][.!?]\h)|(?<=[^.][.!?]\n))lo(?=\h)/mu' => 'Io',
    ];

    /**
     * The repairs of French text. The word Il, whose capital I and small L Tesseract reads as two
     * bars, is written Il where two bars stand alone as a word, because no line of 400,000 typed
     * French lines holds a bar. The star a French broadcaster sets at the start of a line to mark
     * who speaks, which Tesseract reads as x or *x before the letter or the dialogue dash that
     * follows, is written as the star the picture shows, as Tesseract writes it when it reads it
     * right, because no line of those typed lines starts with a small x standing alone before a
     * letter or a spaced dash. Il comes first, so a star read as x before it is seen before a
     * letter.
     *
     * @var array<non-empty-string, string>
     */
    public const array FRENCH = [
        '/(?<![^\s\-*])\|\|(?=\h)/u' => 'Il',
        '/^\*?x(?=-\h|\h+-?\h*\p{L})/mu' => '*',
    ];

    /**
     * The repairs of English text that only the OCR task makes, after those of
     * {@see OcrMisreadings}, because each changes correct typed text too: a slash standing alone
     * before a small word, as in / may, which italic lyrics give, while a typed line writes a slash
     * between two words, so a slash inside parentheses or brackets, as in (shouting / gasping), stays; a one next to am or before a verb a sentence starts with, as in am 1? and
     * 1 think, which would also change the 1 of Formula 1 had; and to read as fo, which would also
     * change the slang fo sho.
     *
     * @var array<non-empty-string, string>
     */
    public const array ENGLISH = [
        '/(?<=^|\h|>|♪)(?<![\p{L}\p{N}\/])\/(?=\h\p{Ll})(?![^(\[\n]*[)\]])/mu' => 'I',
        '/(?<=\b[Aa]m\h)1(?=[?!.,]|$)|(?<![\p{L}\p{N},.])1(?=\h(?:am|was|have|had|will|can|think|know|mean|just|don\'t|didn\'t)\b)/mu' => 'I',
        '/(?<![\p{L}\'’])fo(?![\p{L}\'’])/u' => 'to',
    ];

    /**
     * The repair of the dialogue dash read as an equals sign, which opens a line before a space and
     * a word, in every language. An equals sign that pairs with another in the cue, as a lyric
     * written between two of them, or a line wrapped inside one, stays. It changes no line of
     * 400,000 typed subtitle lines of English, French, and Spanish, whole or wrapped into two lines,
     * and two of Swedish, which are themselves a dash that OCR read as an equals sign. Fix
     * Subtitles writes such a sign as a dash by its own rule, {@see \App\MediaProcessing\Subtitles\Fixing\FixRule::EqualsToDash}.
     *
     * @var array<non-empty-string, string>
     */
    public const array DIALOGUE_DASH = [
        '/^=(?=\h+\p{L}[^=\n]*(?:\n(?:=(?=\h))?[^=\n]*)*\z)/mu' => '-',
    ];

    /**
     * The text with the repairs of its language and format made, `$language` being the code of the
     * Tesseract model that read it, such as eng, and `$dvb` saying whether it was read from a DVB
     * track.
     */
    public static function repair(string $text, string $language, bool $dvb = false): string
    {
        // No read as a backslash and a bracket is repaired from the list of a language that has
        // one, and here for every other language, before the dash that opens its line is read.
        if (OcrMisreadings::listLanguage($language) === '') {
            $text = self::apply($text, OcrMisreadings::NO_READ_AS_BACKSLASH);
        }
        $text = self::apply($text, self::DIALOGUE_DASH);
        if ($language === 'eng') {
            $text = self::apply($text, self::ENGLISH_MUSIC_NOTE);
        }
        $text = self::apply($text, self::MUSIC_NOTE);
        if ($dvb && in_array($language, self::DVB_HYPHEN_LANGUAGES, true)) {
            $text = self::apply($text, self::DVB);
        }
        if ($language === 'ita') {
            return self::apply($text, self::ITALIAN);
        }
        if ($language === 'fra') {
            return OcrMisreadings::repair(self::apply($text, self::FRENCH), 'fra');
        }
        if ($language === 'ell') {
            return self::monotonicGreek($text);
        }
        if ($language !== 'eng') {
            return OcrMisreadings::repair($text, $language);
        }
        $text = OcrMisreadings::repair($text, 'eng');
        $text = self::apply($text, self::ENGLISH);
        // The notes again, because a J before an I read as | or 1 meets a letter only once the I is repaired.
        $text = self::apply(self::apply($text, self::ENGLISH_MUSIC_NOTE), self::MUSIC_NOTE);

        return $dvb ? self::apply($text, self::DVB_ENGLISH) : $text;
    }

    /**
     * The repair of text read from a DVB track, whose standard definition letters Tesseract reads
     * otherwise than those of a Blu-ray or a DVD: a hyphen between two letters, which a broadcast
     * draws wide and Tesseract reads as an em dash, as in re—voiced. Measured on 2,041 cues of three
     * British recordings on 2026-12-18, two of whose text tracks are themselves readings of the
     * pictures, so each cue a repair changed against its text track was looked at in its picture.
     * It is made only in the languages of {@see DVB_HYPHEN_LANGUAGES}.
     *
     * @var array<non-empty-string, string>
     */
    public const array DVB = [
        '/(?<=\p{L})—(?=\p{L})/u' => '-',
    ];

    /**
     * The languages whose subtitles write a hyphen for dialogue and never a dash between two
     * letters, so a dash read there is a hyphen drawn wide. Russian and Greek subtitles write a
     * dash for dialogue and for a break between two words, which 400,000 typed lines of each
     * showed on 2026-12-18, so their dashes stay as read.
     *
     * @var list<string>
     */
    public const array DVB_HYPHEN_LANGUAGES = ['eng', 'spa', 'fra', 'deu', 'ita', 'por', 'nld', 'swe', 'pol', 'kor'];

    /**
     * The repairs of English text read from a DVB track, measured on the same recordings: 'll read
     * as 'L or 'l at the end of a word, as in I'L, and a pipe standing alone for I, as in You and |.
     *
     * @var array<non-empty-string, string>
     */
    public const array DVB_ENGLISH = [
        '/(?<=\p{L})[\'’][Ll](?=[\s.,!?]|$)/mu' => '\'ll',
        '/(?<=\h)\|(?=\h|$)/mu' => 'I',
    ];

    /**
     * Greek text in the monotonic form modern Greek writes, because Tesseract's Greek model also
     * knows the polytonic form and reads a letter with a tonos as one with breathing marks and other
     * accents, such as ὁ for ο and Ἄ for Ά. Each Greek letter loses its smooth and rough breathing,
     * its iota subscript, and any macron or breve, a grave or a circumflex becomes the tonos, and a
     * letter keeps one tonos and its diaeresis. A polytonic mark standing alone, which Tesseract
     * reads an apostrophe as, becomes the apostrophe. Letters of other scripts keep their accents.
     */
    private static function monotonicGreek(string $text): string
    {
        if (preg_match('/[\x{1F00}-\x{1FFF}\x{0300}\x{0313}\x{0314}\x{0342}\x{0345}\x{0374}\x{0384}]/u', $text) !== 1) {
            return $text;
        }
        $text = strtr($text, ["\u{1FBD}" => "'", "\u{1FBF}" => "'", "\u{1FFE}" => "'"]);
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
        if (!is_string($decomposed)) {
            return $text;
        }
        $mapped = preg_replace_callback('/(\p{Greek})(\p{Mn}+)/u', static function (array $match): string {
            $marks = preg_replace(['/[\x{0313}\x{0314}\x{0345}\x{0304}\x{0306}]/u', '/[\x{0300}\x{0342}]/u'], ['', "\u{0301}"], $match[2]) ?? $match[2];

            return $match[1] . (preg_replace('/\x{0301}+/u', "\u{0301}", $marks) ?? $marks);
        }, $decomposed);
        $composed = \Normalizer::normalize($mapped ?? $decomposed, \Normalizer::FORM_C);

        return is_string($composed) ? $composed : $text;
    }

    /** @param array<non-empty-string, string> $patterns */
    private static function apply(string $text, array $patterns): string
    {
        foreach ($patterns as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return $text;
    }
}
