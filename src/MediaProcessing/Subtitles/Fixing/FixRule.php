<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * One rule of the text passes of Fix, which rewrites a cue's text under the option that owns it.
 *
 * Every text rule of {@see CueTextTransformer} and of {@see SrtFile}'s first pass is a case here,
 * and a cue records the rules that changed it, so the Fix preview's tooltip on a row's change
 * labels says, in one sentence for each rule, what changed the cue. A change that no text rule
 * makes, such as a merge or a retime, is said by {@see FixReason::sentence()} instead.
 * `FixRuleTest` holds that every rule has its sentence and that every rule of the passes names
 * its case.
 */
enum FixRule: string
{
    // The rules of CueTextTransformer::transform(), in the order they run.
    case InLawHyphen = 'in_law_hyphen';
    case DoubledQuotes = 'doubled_quotes';
    case LeadingComma = 'leading_comma';
    case DashSpace = 'dash_space';
    case SymbolsOnly = 'symbols_only';
    case TrailingBracket = 'trailing_bracket';
    case EmptyRow = 'empty_row';
    case LeadingLineBreak = 'leading_line_break';
    case DoubleSpaces = 'double_spaces';
    case DoubleDash = 'double_dash';
    case LoneDash = 'lone_dash';
    case SingleSpeakerDash = 'single_speaker_dash';
    case NestedItalics = 'nested_italics';
    case DoubledTag = 'doubled_tag';
    case EmptyTag = 'empty_tag';
    case PunctuationInsideTag = 'punctuation_inside_tag';
    case SpaceInsideBrackets = 'space_inside_brackets';
    case SpaceAroundTags = 'space_around_tags';
    case SpaceAroundBrackets = 'space_around_brackets';
    case SpaceBesideOverrideTag = 'space_beside_override_tag';
    case EmptyPair = 'empty_pair';
    case TagAloneOnRow = 'tag_alone_on_row';
    case MisplacedTag = 'misplaced_tag';
    case BracketInsideTag = 'bracket_inside_tag';
    case TrimmedRows = 'trimmed_rows';
    case DoubledNotes = 'doubled_notes';
    case DoubledTopTag = 'doubled_top_tag';
    case SpaceBeforePunctuation = 'space_before_punctuation';
    case DoubledPunctuation = 'doubled_punctuation';
    case DanglingLetter = 'dangling_letter';
    case PeriodBetweenSpeakers = 'period_between_speakers';
    case MissingFirstDash = 'missing_first_dash';

    // The symbols of CueTextTransformer::fixOpenCloseSymbols().
    case StrayBrace = 'stray_brace';
    case UnclosedItalic = 'unclosed_italic';
    case UnopenedItalic = 'unopened_italic';
    case UnpairedBracket = 'unpaired_bracket';
    case UnpairedParenthesis = 'unpaired_parenthesis';
    case UnpairedQuotationMark = 'unpaired_quotation_mark';
    case UnpairedNote = 'unpaired_note';

    // The rules of SrtFile's first pass over every cue, in the order they run.
    case FontTags = 'font_tags';
    case BrokenNote = 'broken_note';
    case LostNote = 'lost_note';
    case NoteBeforeGuillemet = 'note_before_guillemet';
    case PilcrowNote = 'pilcrow_note';
    case ChineseCharacters = 'chinese_characters';
    case BrokenGreek = 'broken_greek';
    case UnrepairableGreek = 'unrepairable_greek';
    case OtherSpaces = 'other_spaces';
    case FullWidthBrackets = 'full_width_brackets';
    case HtmlEscapeCodes = 'html_escape_codes';
    case BrokenApostrophe = 'broken_apostrophe';
    case BrokenEllipsis = 'broken_ellipsis';
    case CurlyApostrophe = 'curly_apostrophe';
    case EscapedQuotationMark = 'escaped_quotation_mark';
    case CurlyQuotationMarks = 'curly_quotation_marks';
    case LineBreakCodes = 'line_break_codes';
    case SymbolLyricMarkers = 'symbol_lyric_markers';
    case EqualsLyricMarkers = 'equals_lyric_markers';
    case WebVttHeader = 'webvtt_header';
    case ItalicsToBrackets = 'italics_to_brackets';
    case StrayCueNumber = 'stray_cue_number';
    case ThreeRows = 'three_rows';
    case Smiley = 'smiley';
    case BoldAndUnderline = 'bold_and_underline';
    case LongSpace = 'long_space';
    case PipeForI = 'pipe_for_i';
    case LetterLBeforeContraction = 'letter_l_before_contraction';
    case LetterLForI = 'letter_l_for_i';
    case LowercaseI = 'lowercase_i';
    case BracketReadAsLetter = 'bracket_read_as_letter';
    case DoubleLMisread = 'double_l_misread';
    case SlashForI = 'slash_for_i';
    case LetterLJoinedToAWord = 'letter_l_joined_to_a_word';
    case ExclamationMarkReadAsLetter = 'exclamation_mark_read_as_letter';
    case CapitalOInsideAWord = 'capital_o_inside_a_word';
    case ZeroForO = 'zero_for_o';
    case OneAfterI = 'one_after_i';
    case OneForI = 'one_for_i';
    case ContractionMisread = 'contraction_misread';
    case WordsReadAsOne = 'words_read_as_one';
    case ContractionWithoutApostrophe = 'contraction_without_apostrophe';
    case ApostropheReadAsFullStop = 'apostrophe_read_as_full_stop';
    case IanReadAsLan = 'ian_read_as_lan';
    case FrenchIlMisread = 'french_il_misread';
    case FrenchIlYReadAsOne = 'french_il_y_read_as_one';
    case FrenchIciMisread = 'french_ici_misread';
    case LetterLForCapitalI = 'letter_l_for_capital_i';
    case CapitalIForLetterL = 'capital_i_for_letter_l';
    case LostCedilla = 'lost_cedilla';
    case FtReadForEt = 'ft_read_for_et';
    case CapitalOAfterACapital = 'capital_o_after_a_capital';
    case InvertedExclamationMarkReadAsI = 'inverted_exclamation_mark_read_as_i';
    case NoReadAsBackslash = 'no_read_as_backslash';
    case BrokenContraction = 'broken_contraction';
    case TagCase = 'tag_case';
    case DashBesideNote = 'dash_beside_note';
    case LyricRows = 'lyric_rows';
    case InterruptionSpace = 'interruption_space';
    case SpaceAfterPunctuation = 'space_after_punctuation';
    case SplitPossessive = 'split_possessive';
    case EqualsToDash = 'equals_to_dash';
    case EqualsBorderSpace = 'equals_border_space';
    case TranslatorNote = 'translator_note';
    case ParenthesesToBrackets = 'parentheses_to_brackets';
    case SentenceCapital = 'sentence_capital';
    case CueStartCapital = 'cue_start_capital';

    /** The option that runs the rule, which a cue the rule changes records as its reason. */
    public function reason(): FixReason
    {
        return match ($this) {
            self::EmptyRow, self::LeadingLineBreak, self::NestedItalics, self::DoubledTag, self::EmptyTag, self::EmptyPair,
            self::TagAloneOnRow, self::DoubledTopTag, self::StrayBrace, self::UnclosedItalic, self::BrokenNote, self::LostNote,
            self::HtmlEscapeCodes, self::BrokenApostrophe, self::BrokenEllipsis, self::EscapedQuotationMark, self::LineBreakCodes,
            self::WebVttHeader, self::StrayCueNumber, self::PipeForI, self::LetterLBeforeContraction, self::LetterLForI,
            self::LowercaseI, self::BracketReadAsLetter, self::DoubleLMisread, self::SlashForI, self::LetterLJoinedToAWord, self::ExclamationMarkReadAsLetter, self::CapitalOInsideAWord,
            self::ZeroForO, self::OneAfterI, self::OneForI, self::ContractionMisread, self::WordsReadAsOne, self::ContractionWithoutApostrophe,
            self::ApostropheReadAsFullStop, self::IanReadAsLan, self::FrenchIlMisread, self::FrenchIlYReadAsOne, self::FrenchIciMisread, self::LetterLForCapitalI,
            self::CapitalIForLetterL, self::LostCedilla, self::FtReadForEt, self::CapitalOAfterACapital,
            self::InvertedExclamationMarkReadAsI, self::NoReadAsBackslash, self::BrokenContraction, self::TagCase, self::SplitPossessive => FixReason::TextNormalized,
            self::PilcrowNote, self::SymbolLyricMarkers => FixReason::OtherLyricMarkers,
            self::EqualsLyricMarkers => FixReason::EqualsToNotes,
            self::ChineseCharacters => FixReason::ChineseCharactersRemoved,
            self::ItalicsToBrackets => FixReason::ItalicsToSdh,
            self::TranslatorNote => FixReason::TranslatorNotesRemoved,
            self::ParenthesesToBrackets => FixReason::ParenthesesToSdh,
            default => FixReason::TextRestyled,
        };
    }

    /** What the rule did to a cue, as one sentence that names its option first. */
    public function sentence(): string
    {
        return $this->reason()->label() . ' ' . $this->did() . '.';
    }

    /** What the rule did, as the sentence's words after the option's name. */
    private function did(): string
    {
        return match ($this) {
            self::InLawHyphen => 'joined the in-law of a word such as mother-in-law',
            self::DoubledQuotes => 'wrote two apostrophes or two quotation marks in a row as one quotation mark',
            self::LeadingComma => 'removed a comma that started a line',
            self::DashSpace => 'added a space after a dialogue dash',
            self::SymbolsOnly => 'removed text that held only symbols and no word',
            self::TrailingBracket => 'removed an opening bracket or parenthesis that ended a line',
            self::EmptyRow => 'removed an empty row inside the cue, which a subtitle file cannot hold',
            self::LeadingLineBreak => 'removed an empty row at the start of the cue',
            self::DoubleSpaces => 'wrote two or more spaces in a row as one space',
            self::DoubleDash => 'removed a second dash after a dialogue dash',
            self::LoneDash => 'removed a row that held only a dialogue dash',
            self::SingleSpeakerDash => 'removed the dialogue dash of a cue that one person speaks',
            self::NestedItalics => 'removed an italic tag inside another italic tag, which ended the italics too early',
            self::DoubledTag => 'removed an italic or bold tag written twice in a row',
            self::EmptyTag => 'removed an italic or bold tag around nothing',
            self::PunctuationInsideTag => 'moved a punctuation mark after a closing tag inside the tag',
            self::SpaceInsideBrackets => 'removed a space just inside a bracket, a parenthesis, or a tag',
            self::SpaceAroundTags => 'added a space between a word and an italic or bold tag',
            self::SpaceAroundBrackets => 'added a space between a word and a bracket or a parenthesis',
            self::SpaceBesideOverrideTag => 'removed a space between an ASS override tag and a bracket or a parenthesis',
            self::EmptyPair => 'removed brackets, parentheses, or braces around nothing',
            self::TagAloneOnRow => 'joined a tag left alone on the first or the last row to the row beside it',
            self::MisplacedTag => 'removed a closing tag at the start of a line or an opening tag at the end of one',
            self::BracketInsideTag => 'moved a bracket or a parenthesis inside the italic tag beside it',
            self::TrimmedRows => 'removed the spaces at the start or the end of a line',
            self::DoubledNotes => 'wrote a run of music notes as one note',
            self::DoubledTopTag => 'removed a top-of-screen tag written twice',
            self::SpaceBeforePunctuation => 'removed a space before a punctuation mark',
            self::DoubledPunctuation => 'wrote a punctuation mark, a bracket, or a parenthesis typed twice in a row once',
            self::DanglingLetter => 'moved a one-letter word at the end of a line to the start of the next line',
            self::PeriodBetweenSpeakers => 'added a period where the first speaker\'s words end before the second speaker\'s dash',
            self::MissingFirstDash => 'added a dialogue dash to the first speaker of a cue that gives the second speaker one',
            self::StrayBrace => 'repaired a brace that opens or closes no ASS tag, which became the bracket it was typed for or was removed, or closed an ASS tag the cue left open',
            self::UnclosedItalic => 'closed an italic tag the cue opened and never closed',
            self::UnopenedItalic => 'added the opening italic tag of a closing tag the cue never opened',
            self::UnpairedBracket => 'added the bracket that pairs with one the cue left open or unopened',
            self::UnpairedParenthesis => 'added the parenthesis that pairs with one the cue left open or unopened',
            self::UnpairedQuotationMark => 'added the quotation mark that pairs with one the cue left open',
            self::UnpairedNote => 'added the music note that pairs with one the lyric left open or unopened',
            self::FontTags => 'removed a font tag, which colors the text',
            self::BrokenNote => 'wrote a music note that a wrong encoding broke, or that a converter wrote as a tag, as a note',
            self::LostNote => 'wrote a music note that a code page without one turned into a question mark as a note',
            self::NoteBeforeGuillemet => 'wrote a music note followed by a guillemet as one note',
            self::PilcrowNote => 'wrote a pilcrow as a music note',
            self::ChineseCharacters => 'removed the Chinese characters',
            self::BrokenGreek => 'repaired Greek text that a wrong character set broke',
            self::UnrepairableGreek => 'removed Greek text that a wrong character set broke past repair',
            self::OtherSpaces => 'wrote a space of another kind, such as a no-break space, as a plain space',
            self::FullWidthBrackets => 'wrote full-width brackets or parentheses as plain ones',
            self::HtmlEscapeCodes => 'wrote an HTML escape code, such as &amp;, as the character it stands for',
            self::BrokenApostrophe => 'wrote an apostrophe that a wrong encoding broke, or that an escape code stood for, as an apostrophe',
            self::BrokenEllipsis => 'wrote an ellipsis that a wrong encoding broke as an ellipsis',
            self::CurlyApostrophe => 'wrote a curly apostrophe or a backtick as a straight apostrophe',
            self::EscapedQuotationMark => 'wrote a quotation mark that an escape code stood for as a quotation mark',
            self::CurlyQuotationMarks => 'wrote curly quotation marks as straight ones',
            self::LineBreakCodes => 'wrote a carriage return or the line break code of another format, such as <br>, as a line break',
            self::SymbolLyricMarkers => 'wrote the symbols around a lyric, such as # or *, as music notes',
            self::EqualsLyricMarkers => 'wrote the equals signs around a lyric as music notes',
            self::WebVttHeader => 'removed the header of a WebVTT file, which a converter left in the cue',
            self::ItalicsToBrackets => 'wrote the italic text as a sound description in brackets',
            self::StrayCueNumber => 'removed the cue\'s own number, left on a row of its own below its text',
            self::ThreeRows => 'joined the rows of a cue that held three or more rows into one row',
            self::Smiley => 'removed a smiley',
            self::BoldAndUnderline => 'removed a bold or underline tag',
            self::LongSpace => 'wrote a run of four or more spaces as a double dash',
            self::PipeForI => 'wrote a capital I that OCR read as a pipe, as in |\'m or So was |, as I',
            self::LetterLBeforeContraction => 'wrote a capital I that OCR read as the letter L before a contraction, as in l\'m, as I',
            self::LetterLForI => 'wrote a capital I that OCR read as a small L standing alone, as in l have or I-l was, as I',
            self::LowercaseI => 'wrote a small i standing alone, as in i think, as a capital I',
            self::BracketReadAsLetter => 'wrote a closing bracket that OCR read as a letter before a colon, as in [ON TVI:, or as a pipe at the end of a line, as a bracket',
            self::DoubleLMisread => 'wrote the ll that OCR read as one l after a word such as I or you, or as three, as in I\'l, I\'lll, or willl, as ll',
            self::SlashForI => 'wrote a capital I that OCR read as a slash before a contraction, as in /\'m, as I',
            self::LetterLJoinedToAWord => 'wrote a capital I that OCR read as a small L joined to the word after it, as in lwant, lcan\'t, or lsn\'t, as I',
            self::ExclamationMarkReadAsLetter => 'wrote an exclamation mark that OCR read as a one, a small L, or a pipe beside another, as in Hey!1 or youl!, as an exclamation mark',
            self::CapitalOInsideAWord => 'wrote a capital O that OCR read inside a word of small letters, as in yOu, as a small o',
            self::ZeroForO => 'wrote an o that OCR read as a zero, as in S0 for So or everyb0dy, as an o',
            self::OneAfterI => 'removed a one that OCR read after the word I, as in l1 think',
            self::OneForI => 'wrote a capital I that OCR read as a one, as in 1t or I-1 see, as an I',
            self::ContractionMisread => 'wrote I\'m that OCR read as I\'am as I\'m',
            self::WordsReadAsOne => 'parted two words that OCR read as one, as in itis or ofthe',
            self::ContractionWithoutApostrophe => 'added the apostrophe that OCR lost from a contraction that is no word without it, as in Dont',
            self::ApostropheReadAsFullStop => 'wrote an apostrophe that OCR read as a full stop or a comma with a space on each side, inside a word such as didn\'t, as an apostrophe',
            self::IanReadAsLan => 'wrote the name Ian that OCR read as lan as Ian',
            self::FrenchIlMisread => 'wrote the French il or ils that OCR read as ll, lls, a capital I and a one, a pipe and an exclamation mark, or two pipes, with a capital where it opens a sentence',
            self::FrenchIlYReadAsOne => 'wrote as two words the French il y that OCR read as one, as in Ily or s\'ily',
            self::FrenchIciMisread => 'wrote the French ici that OCR read as lvl, with a capital where it opens a sentence',
            self::LetterLForCapitalI => 'wrote a capital I that OCR read as a small L at the start of a word, as in lt\'s, lci, or lmpossible, as I',
            self::CapitalIForLetterL => 'wrote as l the small L of a French l\' that OCR read as a capital I, as in Je I\'ai vu',
            self::LostCedilla => 'wrote the French ça that was written without its cedilla, as in Ca va, as ça',
            self::FtReadForEt => 'wrote as Et the French Et that OCR read as Ft',
            self::CapitalOAfterACapital => 'wrote a small o that OCR read as a capital after the capital that starts a word, as in SOm, as a small o',
            self::InvertedExclamationMarkReadAsI => 'wrote as ¡ the Spanish inverted exclamation mark that OCR read as a small i, as in iVamos!',
            self::NoReadAsBackslash => 'wrote as No the word No that OCR read as a backslash and a bracket, as in = \\[e}, and the dialogue dash before it as a dash',
            self::BrokenContraction => 'wrote a quotation mark or a broken character inside a contraction, as in can"t, as an apostrophe',
            self::TagCase => 'wrote an italic or bold tag in capitals, such as <I>, in small letters',
            self::DashBesideNote => 'removed a dash between a music note and the edge of its line',
            self::LyricRows => 'wrote two rows of one lyric, each between notes, as one lyric between two notes',
            self::InterruptionSpace => 'added a space after the double dash of an interruption, as in gonna-- I\'m',
            self::SpaceAfterPunctuation => 'added a space after a punctuation mark that a word followed directly',
            self::SplitPossessive => 'joined a possessive that OCR split from its name, as in sarah \'s',
            self::EqualsToDash => 'wrote an equals sign that opens a line and pairs with none as a dialogue dash',
            self::EqualsBorderSpace => 'added a space inside the equals signs around a title, as in = TITLE =',
            self::TranslatorNote => 'removed a translator\'s note in parentheses',
            self::ParenthesesToBrackets => 'wrote a line in parentheses as a sound description in brackets',
            self::SentenceCapital => 'capitalized the first word of a sentence',
            self::CueStartCapital => 'capitalized the first word of the cue, because the cue before it ended a sentence',
        };
    }
}
