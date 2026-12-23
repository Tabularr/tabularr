<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\EnglishWords\EnglishWordsReadWithL;

/**
 * The repairs of what OCR misreads, which Fix Subtitles' Repair Text Errors makes in a subtitle of
 * the language and Add SRT Files from Image-Based Subtitles makes in what Tesseract
 * read of the language, from this one list, so the two never repair differently and New Subtitles'
 * Text errors alert counts every one.
 *
 * A repair is here only when it changes no line of 400,000 typed subtitle lines of its language,
 * whole or wrapped into two lines, because Repair Text Errors promises to change no correct text.
 * The French cedilla is the one exception: Ça written Ca changes 1,180 typed lines, and each of
 * them is a word that lost its cedilla, which a person types as often as OCR misreads it and which
 * is wrong whoever wrote it, so Repair Text Errors says that it restores a lost cedilla. A repair
 * that changes correct typed lines stays in the OCR task alone, in
 * {@see \App\MediaProcessing\Subtitles\Ocr\OcrRepairs}. Each repair is a case of {@see FixRule},
 * whose sentence says what OCR misread, and its patterns, which run in the order given.
 */
final class OcrMisreadings
{
    /**
     * An o read as a zero inside a word, as in everyb0dy or s0y, which is a capital O before a
     * capital. A zero that ends an override code, such as \u0 or \s0 in a tag left open before a
     * word, stays. No word of the languages that take it holds a zero between two letters.
     *
     * @var array<non-empty-string, string>
     */
    private const array ZERO_INSIDE_A_WORD = [
        '/(?<=\p{L})(?<!\\\\\p{L})(?<!\\\\\p{L}\p{L})0(?=\p{Lu})/u' => 'O',
        '/(?<=\p{L})(?<!\\\\\p{L})(?<!\\\\\p{L}\p{L})0(?=\p{L})/u' => 'o',
    ];

    /**
     * No read in a dialogue line as one or two backslashes, a bracket, an e or an o, and a brace or a
     * bracket for the mark after it, as in = \[e}, which Tesseract writes for - No. and - No, in a large
     * picture whatever the model, and the dialogue dash before it, which it reads as an equals sign, a
     * 2, a 3, an a, or two letters, as a dash. The brace looks the same for every mark, so the mark is
     * taken from what follows on the line: an exclamation or a question mark that follows is kept, a
     * word in lower case takes a comma, because no sentence goes on in lower case after a full stop,
     * and the end of the line or a word with a capital takes a full stop. Tesseract wrote the misread
     * only where the word and its mark were the whole line, and there a brace was a full stop in 15 of
     * 28 English lines, a comma in 11, and an exclamation mark in 2, whether it read an e or an o, while
     * a closing bracket at the end of the line was a comma in each of the 3 lines that held one, so
     * it takes a comma. A word with a capital follows a comma too, as in No, I know, but a full stop
     * there keeps right every line the repair wrote right before, and a person who checks the subtitle
     * sees it as any other OCR line. No typed subtitle line holds a backslash before a bracket.
     *
     * @var array<non-empty-string, string>
     */
    public const array NO_READ_AS_BACKSLASH = [
        '/^(?:=|[23a]|S[lHN])\h+(?=\\\\{1,2}\'?\h?\[[eo][}\]])/mu' => '- ',
        '/\\\\{1,2}\'?\[[eo][}\]](?=[!?])/u' => 'No',
        '/\\\\{1,2}\'?\[[eo]\}(?=\h+\p{Ll})/u' => 'No,',
        '/\\\\{1,2}\'?\[[eo]\](?=\h*$)/mu' => 'No,',
        '/\\\\{1,2}\'?\[[eo]\}/u' => 'No.',
    ];

    /**
     * What stands before a small L that opens an English word: no letter, digit, or apostrophe, no
     * sign of a path, an address, a tag, or an escape code such as &lt;, and no hyphen or full stop
     * right after a letter, as in the domain of an address. A dialogue dash may stand there.
     */
    private const string BEFORE_AN_L_READ_FOR_I = '(?<![\p{L}\p{N}\'’&\/\\\\_@{<])(?<![\p{L}\p{N}][.\-])';

    /**
     * The words that lvl follows in French where it is short for level, as in mon lvl, and that ici
     * never follows. The un of quelqu'un is no such word.
     */
    private const string BEFORE_A_LEVEL = '(?<!\ble\s|\bla\s|\bles\s|(?<!quelqu[\'’])\bun\s|\bdu\s|\bde\s|\bdes\s|\bau\s|\baux\s|\bce\s|\bcet\s|\bces\s|\bmon\s|\bton\s|\bson\s|\bmes\s|\btes\s|\bses\s|\bnotre\s|\bvotre\s|\bleur\s|\bquel\s|\bmême\s|\bhaut\s|\bbas\s|\bchaque\s)';

    /** The ISO 639-2 codes of the languages that have a list. */
    public const array LANGUAGES = ['eng', 'fra', 'swe', 'spa'];

    /**
     * The repairs of English text, in the order they run. They run only on English text, because
     * French and Italian write l' and a lone i, which the first repairs would change.
     *
     * @var array<string, array<non-empty-string, string>>
     */
    public const array ENGLISH = [
        // No read as a backslash and a bracket, as in = \[e}, which {@see NO_READ_AS_BACKSLASH} says, first, so the repairs of a dash and a pipe meet the word.
        FixRule::NoReadAsBackslash->value => self::NO_READ_AS_BACKSLASH,
        // A closing bracket read as I, a small L, a pipe, a one, or J before a colon, as in [ON TVI:, where no bracket closes later in the cue, and one read as a pipe at the end of a line, as in [ Screaming |. It comes before the repairs of a pipe, which would read that pipe as I.
        FixRule::BracketReadAsLetter->value => [
            '/\[([^\[\]\n]*\p{Lu})[Il|1J](?=:)(?![^\[]*\])/u' => '[$1]',
            '/(\[[^\[\]\n]*?)\|(?=\h*$)/mu' => '$1]',
        ],
        // I read as a pipe: before a contraction or a word in small letters, as in |'m or | think, standing alone between spaces or before a punctuation mark, as in So was |., and joined to a name, as in |zayoi. A pipe between words of another kind, such as a name in capitals, and two pipes in a row stay.
        FixRule::PipeForI->value => [
            '/(?<![\p{L}\p{N}<\/\-])\|(?=[\'’](?:ll|m|d|ve)\b|\h+\p{Ll})/u' => 'I',
            '/(?<![\p{L}\p{N}])\|\h(?=[\'’](?:ll|m|d|ve)\b)/u' => 'I',
            '/(?<![\p{L}\p{N}|])\|(?=[.,!?;:])/u' => 'I',
            '/(?<=\h|^)\|(?=\h|$)/mu' => 'I',
            '/(?<![\p{L}\p{N}|])\|(?=\p{Ll}{2})/u' => 'I',
        ],
        // I read as a slash before a contraction, as in /'m.
        FixRule::SlashForI->value => ['/(?<![\p{L}\p{N}\/])\/(?=[\'’](?:ll|m|d|ve)\b)/u' => 'I'],
        // I read as a small or capital L before a contraction, as in l'm or L'll.
        FixRule::LetterLBeforeContraction->value => ['/(?<![\p{L}\p{N}<\/\-\'’])[lL](?=[\'’](?:ll|m|d|ve)\b)/u' => 'I'],
        // I read as a small L standing alone: before a word, as in l have, after a dialogue dash, as in -l can't, after the dash of a stammer, as in I-l was, and beside an ellipsis, as in l... or ...l guess. A capital L, as in L.A. or a name, a unit after a number, as in 2 l, and a word that starts with l after a dash, as in -like, stay.
        FixRule::LetterLForI->value => [
            '/(?<![\p{L}\p{N}<\/\-\'’.])(?<!\d\h)l(?=\h+\p{L})/u' => 'I',
            '/^(-\h?)[l|](?=\h|[\'’](?:ll|m|d|ve)\b)/mu' => '$1I',
            '/(?<=\bI-)l(?=[\h\-.,!?…]|[\'’])/u' => 'I',
            '/(?<![\p{L}\p{N}\'’])l(?=\.\.\.|…)/u' => 'I',
            '/(?<=\.\.\.|…)l(?=\h+\p{L})/u' => 'I',
        ],
        // I read as a small L joined to the word after it, as in lcan't, which is I can't, and lsn't, which is Isn't.
        FixRule::LetterLJoinedToAWord->value => [
            '/(?<![\p{L}\p{N}\'’\-])l(?=(?:can|won|don|didn|couldn|wouldn|shouldn|wasn|haven|hadn)[\'’]t(?![\p{L}\p{N}]))/u' => 'I ',
            '/(?<![\p{L}\p{N}\'’\-])l(?=sn[\'’]t(?![\p{L}\p{N}]))/u' => 'I',
            '/' . self::BEFORE_AN_L_READ_FOR_I . 'l(?=(?:' . EnglishWordsReadWithL::AFTER_I . ')(?![\p{L}\p{N}]|\.\p{L}))/u' => 'I ',
        ],
        // The I of a word read as a small L, as in lt, lnspector, or lmpossible, where the rest is that of an English word that starts with I. The abbreviation lt before a mark, as in Yes, lt., the logarithm ln(x), and the command ls -l stay.
        FixRule::LetterLForCapitalI->value => [
            '/' . self::BEFORE_AN_L_READ_FOR_I . 'l(?!t(?:[!?,]|\.(?!\.))|[ns]\h?\(|s\h-\p{L})(?=(?:' . EnglishWordsReadWithL::WORDS_WITH_I . ')(?![\p{L}\p{N}]|\.\p{L}))/u' => 'I',
        ],
        // A lone small i, as in i think or i'm. The i of Hawai'i and of i.e. stays, and so does an i cut off by a dash, as in Nicole, i--, which may start any word.
        FixRule::LowercaseI->value => ['/(?<![\p{L}\p{N}<\/\-\'’.])(?<!\{\p{L}:)i(?=[\'’](?:ll|m|d|ve)\b|(?![\p{L}\p{N}\'’\-]|\.\p{L}))/u' => 'I'],
        // The ll of a contraction read as one l after a pronoun, as in I'l, or as three, as in I'lll, and three l at the end of a word, as in willl. Li'l, which writes one l, stays, and so does a Roman numeral read with l, as in Vlll.
        FixRule::DoubleLMisread->value => [
            '/(?<![\p{L}\p{N}\'’])(I|[Yy]ou|[Hh]e|[Ss]he|[Ii]t|[Ww]e|[Tt]hey|[Tt]hat|[Tt]here|[Ww]ho|[Ww]hat|[Tt]his)([\'’])l(?![\p{L}\p{N}])/u' => '$1$2ll',
            '/(?<=\p{Ll}|[\'’])lll(?![\p{L}\p{N}])/u' => 'll',
        ],
        // An exclamation mark read as a one, a small L, or a pipe right after another, as in Hey!1l, because a written line holds 1! but not !1, and one read as a small L after you, no, go, or off, as in youl!, before another, the end of the line, or a sentence that starts, because those words with an l are no word.
        FixRule::ExclamationMarkReadAsLetter->value => [
            '/![1l|]{3}(?![\p{L}\p{N}\'’])/u' => '!!!!',
            '/![1l|]{2}(?![\p{L}\p{N}\'’])/u' => '!!!',
            '/![1l|](?![\p{L}\p{N}\'’])/u' => '!!',
            '/(?<![\p{L}\p{N}\'’])([Yy]ou|[Nn]o|[Gg]o|[Oo]ff)l(?=!|\h*$|\h+[\p{Lu}"“])/mu' => '$1!',
        ],
        // A capital O inside a short word of small letters, as in yOu, yOur, or yOu're. A word that starts with a capital, such as McOwen, and a longer word, which two words joined by a lost space may be, as in modelOldsmobile, stay.
        FixRule::CapitalOInsideAWord->value => ['/(?<![\p{L}\p{N}\'’])(\p{Ll}{1,2})O(?=\p{Ll}{0,4}(?![\p{L}\p{N}]))/u' => '$1o'],
        // An o read as a zero: in So, No, Go, Do, or To, as in S0 or SO0, before a word, a punctuation mark, or the end of the line, so a season such as S0 E1 stays, and between two letters, as in everyb0dy, where it is a capital O before a capital. A zero that ends an override code, such as \u0 or \s0 in a tag left open before a word, stays.
        FixRule::ZeroForO->value => [
            '/(?<![\p{L}\p{N}\\\\])([SsNnGgDdTt])O?0(?=\h+(?:I\b|\p{Ll})|[,.!?]|$)/mu' => '$1o',
            ...self::ZERO_INSIDE_A_WORD,
        ],
        // A one read after the word I, as in l1 think or |1 think.
        FixRule::OneAfterI->value => ['/(?<![\p{L}\p{N}\'’])[Il|]1(?=\h+\p{L}|[\'’](?:m|ll|d|ve)\b)/u' => 'I'],
        // I read as a one: in It, as in 1t, which is It where a sentence or a line starts and it elsewhere, and after the dash of a stammer, as in I-1 see.
        FixRule::OneForI->value => [
            '/(?:^|(?<=^-)|(?<=^-\h)|(?<=^J\h)|(?<=^♪\h)|(?<=[.!?…]\h)|(?<=\p{Lu}-)|(?<=>))1t(?=[\'’]s\b|(?![\p{L}\p{N}\'’]))/mu' => 'It',
            '/(?<![\p{L}\p{N}\'’])1t(?=[\'’]s\b|(?![\p{L}\p{N}\'’]))/u' => 'it',
            '/(?<=\bI-)1(?=[\h\-.,!?…]|[\'’])/u' => 'I',
        ],
        // I'm read as I'am.
        FixRule::ContractionMisread->value => ['/(?<![\p{L}\p{N}\'’])I([\'’])am(?![\p{L}\p{N}\'’])/u' => 'I$1m'],
        // Two words read as one: Iam before a word in small letters, which leaves the name Iam before a capital, itis and itisn't, and of joined to a short word after it, as in ofthe or ofyour.
        FixRule::WordsReadAsOne->value => [
            '/(?<![\p{L}\p{N}\'’\-])Iam(?=\h+\p{Ll})/u' => 'I am',
            '/(?<![\p{L}\p{N}\'’\-])([Ii])t(is(?:n[\'’]t)?)(?![\p{L}\p{N}\'’\-])/u' => '$1t $2',
            '/(?<![\p{L}\p{N}\'’\-])([Oo]f)(the|your|my|his|her|our|their|a|an|it|this|that|them|us|me|you|all)(?![\p{L}\p{N}\'’\-])/u' => '$1 $2',
        ],
        // A contraction of not read without its apostrophe, as in Dont or Didnt. Cant, wont, and the other contractions whose bare form is a word stay.
        FixRule::ContractionWithoutApostrophe->value => ['/(?<![\p{L}\p{N}\'’\-])(do|does|did|is|are|was|were|has|have|had|could|should|would|must|need)(n)(t)(?![\p{L}\p{N}\'’\-])/iu' => "$1$2'$3"],
        // The name Ian read as lan, whose capital I a broadcast's font draws as Tesseract reads a small L. Lan is no English word in small letters, while LAN in capitals is one and stays.
        FixRule::IanReadAsLan->value => ['/(?<![\p{L}\p{N}\'’\-])lan(?![\p{L}\p{N}\-])/u' => 'Ian'],
        // An apostrophe read as a full stop, a comma, or an apostrophe with a space on each side, as in didn . t.
        FixRule::ApostropheReadAsFullStop->value => ['/(?<=\p{L}n)\h[.,\'’]\h(?=t(?![\p{L}\p{N}]))/u' => "'"],
    ];

    /**
     * The repairs of French text, in the order they run. Il, Ils, Ici, and Ça are written as French
     * writes them, with a capital where they open a sentence, and il and ils in small letters inside
     * one. Pounds after a number, as in 5 lbs, and Louis II stay.
     *
     * @var array<string, array<non-empty-string, string>>
     */
    public const array FRENCH = [
        FixRule::NoReadAsBackslash->value => self::NO_READ_AS_BACKSLASH,
        // Il read as ll, a capital I and a one, a pipe and an exclamation mark, or two pipes before a word, and Ils read as lls. Inside a sentence, after a word, a comma, a semicolon, or a colon, or after the hyphen of a question such as fait-il, the word is il or ils in small letters, and elsewhere it opens a sentence and takes its capital.
        FixRule::FrenchIlMisread->value => [
            '/(?<=[\p{L}\p{N},;:]\h|\p{L}-)(?:I1|\|!|ll|\|\|)(?=\h+\p{L})/u' => 'il',
            '/(?<![\p{L}\p{N}\'’|])(?:I1|\|!|ll|\|\|)(?=\h+\p{L})/u' => 'Il',
            '/(?<=[\p{L}\p{N},;:]\h|\p{L}-)lls(?![\p{L}\p{N}])/u' => 'ils',
            '/(?<![\p{L}\p{N}\'’])lls(?![\p{L}\p{N}])/u' => 'Ils',
        ],
        // Il y read as one word, as in Ily or s'ily.
        FixRule::FrenchIlYReadAsOne->value => ['/(?<![\p{L}\p{N}])([Ii])ly(?![\p{L}\p{N}])/u' => '$1l y'],
        // Ici read as lvl, its c as a v, with a capital where it opens a sentence and in small letters inside one, as in assis lvl or d'lvl. Beside a number, before up or max, and after a word such as le or mon, lvl may be short for level and stays.
        FixRule::FrenchIciMisread->value => [
            '/(?<=[\p{L}\p{N},;:]\s|\p{L}[\'’\-])' . self::BEFORE_A_LEVEL . '(?<!\d\s)lvl(?![\p{L}\p{N}]|\.?\h?\d|\h(?:up|max)\b)/iu' => 'ici',
            '/(?<![\p{L}\p{N}\'’\-,;:])(?<![\p{L}\p{N},;:]\s)lvl(?![\p{L}\p{N}]|\.?\h?\d|\h(?:up|max)\b)/u' => 'Ici',
        ],
        // A capital I read as a small L at the start of a word, before a consonant, as in lci, lmpossible, or ltalie. No French word starts with l and a consonant other than l, and what would become no word either stays: lvl and lvvan, which are misread in more than their I, and the abbreviations lbs, lcd, lsd, ltd, and lgbt.
        FixRule::LetterLForCapitalI->value => ['/(?<![\p{L}\p{N}\'’\-])(?<!\d\h)l(?!v[lv]|(?:bs|cd|sd|td)(?![\p{L}\p{N}])|gbt)(?=[bcdfgkmnprstvz]\p{L})/u' => 'I'],
        // The l of l' read as a capital I before a vowel or an h, as in I'homme. Tesseract reads the J' of J'ai and the L' that opens a sentence right, so an I' it writes is a small l'. An English I'm or I'll inside French text stays.
        FixRule::CapitalIForLetterL->value => ['/(?<![\p{L}\p{N}])I(?=[\'’][aeiouyhéèêàâîôû])/u' => 'l'],
        // Ça written without its cedilla, as in Ca va. The abbreviation ca. before a year, and CA in capitals, stay.
        FixRule::LostCedilla->value => [
            '/(?<![\p{L}\p{N}])Ca(?![\p{L}\p{N}\'’]|\.\h?\d)/u' => 'Ça',
            '/(?<![\p{L}\p{N}])ca(?![\p{L}\p{N}\'’]|\.\h?\d)/u' => 'ça',
        ],
        // Et read as Ft. Feet after a number, as in 6 Ft, stays.
        FixRule::FtReadForEt->value => ['/(?<![\p{L}\p{N}])(?<!\d\h)Ft(?![\p{L}\p{N}])/u' => 'Et'],
    ];

    /**
     * The repairs of Swedish text, in the order they run.
     *
     * @var array<string, array<non-empty-string, string>>
     */
    public const array SWEDISH = [
        FixRule::NoReadAsBackslash->value => self::NO_READ_AS_BACKSLASH,
        // A small o read as a capital after the capital that starts a word, as in SOm. A word in capitals, such as SOS, stays.
        FixRule::CapitalOAfterACapital->value => ['/(?<![\p{L}\p{N}\'’])(\p{Lu})O(?=\p{Ll}+(?![\p{L}\p{N}]))/u' => '$1o'],
        FixRule::ZeroForO->value => self::ZERO_INSIDE_A_WORD,
    ];

    /**
     * The repairs of Spanish text, in the order they run.
     *
     * @var array<string, array<non-empty-string, string>>
     */
    public const array SPANISH = [
        FixRule::NoReadAsBackslash->value => self::NO_READ_AS_BACKSLASH,
        FixRule::ZeroForO->value => self::ZERO_INSIDE_A_WORD,
        // The ¡ that opens an exclamation read as a small i before the capital of its first word, as in iVamos! or -iNo, where this line of the cue or a later one ends in an exclamation mark. A word written with a small i before a capital, such as iPhone, is one of {@see I_BEFORE_A_CAPITAL} and stays.
        FixRule::InvertedExclamationMarkReadAsI->value => [
            '/(?<![\p{L}\p{N}\'’¡¿])(?!' . self::I_BEFORE_A_CAPITAL . '(?![\p{L}\p{N}]))i(?=\p{Lu})(?=(?:[^\n]*\n)*?[^\n]*!\h*$)/mu' => '¡',
        ],
    ];

    /**
     * The words written with a small i before a capital, which the repair of a Spanish ¡ read as i
     * leaves as they are. None of them is in 400,000 typed subtitle lines of English, French,
     * Swedish, or Spanish, which hold no such word at all, so the list holds the names of the
     * products that are written this way.
     */
    private const string I_BEFORE_A_CAPITAL = '(?:iPhone|iPad|iPod|iMac|iTunes|iCloud|iOS)';

    /**
     * The repairs of one language, by the code of its Tesseract model, such as eng, each with its
     * rule, in the order they run. A language with none gives an empty list.
     *
     * @return list<array{FixRule, array<non-empty-string, string>}>
     */
    public static function of(string $language): array
    {
        $repairs = match (self::listLanguage($language)) {
            'eng' => self::ENGLISH,
            'fra' => self::FRENCH,
            'swe' => self::SWEDISH,
            'spa' => self::SPANISH,
            default => [],
        };
        $list = [];
        foreach ($repairs as $rule => $patterns) {
            $list[] = [FixRule::from($rule), $patterns];
        }

        return $list;
    }

    /**
     * The language whose list a subtitle gets when that language decides its repairs, by the ISO
     * 639-2 code, such as fra, or '' for a language with no list and for none, which all get the
     * same repairs, none of this class.
     */
    public static function listLanguage(?string $language): string
    {
        return $language !== null && in_array($language, self::LANGUAGES, true) ? $language : '';
    }

    /** The text with every repair of the language made, as the OCR task makes them. */
    public static function repair(string $text, string $language): string
    {
        foreach (self::of($language) as [, $patterns]) {
            foreach ($patterns as $pattern => $replacement) {
                $text = preg_replace($pattern, $replacement, $text) ?? $text;
            }
        }

        return $text;
    }
}
