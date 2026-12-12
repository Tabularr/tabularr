<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * A repair under Repair Text Errors and a restyle under Restyle Punctuation and Capitals never
 * leave fewer words on screen than a cue had, judged by the text a player shows, which hides an
 * ASS override block and a tag.
 *
 * The first cue is cue 72 of a streaming subtitle, whose speaker label was typed with a brace for
 * its opening bracket. The fix closed the brace at the end of the cue, which turned the label and
 * every word after it into one override block a player hides, and left the row with its dash.
 */
#[AllowMockObjectsWithoutExpectations]
final class FixKeepsEveryWordTest extends TestCase
{
    /** Cue 72 as the subtitle holds it. */
    private const string CUE_72 = "- As much of a running start as you can.\n- {Heyman] ISpeed. Hit him like ISpeed.";

    /** Each cue of the cases a symbol repair or a restyle could take words from. */
    private const array CASES = [
        self::CUE_72,
        '{sighs) I can\'t do this anymore.',
        'I told you { we should leave now.',
        'Hello {there',
        '{\\an8 Where are you going tonight?',
        'Go {\\i1now please',
        'Heyman} Speed. Hit him like Speed.',
        '[Heyman} Speed. Hit him like Speed.',
        'Hello }{ world',
        "{Heyman] Speed.\n{Laura] Hi.",
        "- Who is it?\n- {",
        'Where are you {going tonight}?',
        '<i>Where are you going tonight?',
        'Where are you going tonight?</i>',
        '<i Where are you going tonight?',
        'Where are you going tonight?</i',
        'Wait <i>for me',
        '<b>Hello there',
        'Hello <font color="red">there',
        '&lt;i&gt;Hello there&lt;/i&gt;',
        '[Heyman Speed. Hit him like Speed.',
        '(sighs I can\'t do this.',
        '"Where are you going tonight?',
        'Where are you going tonight?"',
        '♪ La la la, sing with me',
        "No!\nNo!\nNo!",
        "- Where?\n- [",
    ];

    /** The subtitle fixtures of the tests that hold real dialogue in SubRip. */
    private const array FIXTURE_GLOBS = [
        'tests/Fixtures/SubFixer/input/*.srt',
        'tests/Fixtures/SpeechSync/*.srt',
        'tests/Fixtures/LanguageDetection/*.srt',
    ];

    private ?FixPreview $preview = null;

    public function testCue72KeepsItsSpeakerLabelAndWordsWithSubtitleCleaningOff(): void
    {
        self::assertSame(
            ["- As much of a running start as you can.\n- [Heyman] ISpeed. Hit him like ISpeed."],
            $this->fixedCues([self::CUE_72], [...FixBuiltInPresets::STANDARD, 'clean_first' => false]),
        );
    }

    /** Subtitle Cleaning keeps a speaker label in brackets, so the label and the words stay. */
    public function testCue72KeepsItsSpeakerLabelAndWordsWithSubtitleCleaningOn(): void
    {
        self::assertSame(
            ["- As much of a running start as you can.\n- [Heyman] ISpeed. Hit him like ISpeed."],
            $this->fixedCues([self::CUE_72], [...FixBuiltInPresets::STANDARD, 'clean_first' => true]),
        );
    }

    /**
     * Each brace that opens or closes no override block, and the cue Repair Text Errors makes of it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function strayBraces(): iterable
    {
        yield 'a brace a bracket closes becomes the bracket' => ['{Heyman] Speed.', '[Heyman] Speed.'];
        yield 'a brace a parenthesis closes becomes the parenthesis' => ['{sighs) I can\'t.', '(sighs) I can\'t.'];
        yield 'a brace on each row a bracket closes' => ["{Heyman] Speed.\n{Laura] Hi.", "[Heyman] Speed.\n[Laura] Hi."];
        yield 'a brace in the middle of a cue goes' => ['I told you { we should leave now.', 'I told you we should leave now.'];
        yield 'a brace before a word goes' => ['Hello {there', 'Hello there'];
        yield 'a closing brace nothing opened goes' => ['Heyman} Speed.', 'Heyman Speed.'];
        yield 'a closing brace after a bracket becomes the bracket' => ['[Heyman} Speed.', '[Heyman] Speed.'];
        yield 'an override tag nothing closes closes after its codes' => ['{\\an8 Where are you going?', '{\\an8}Where are you going?'];
        yield 'an italic switch nothing closes closes after its codes' => ['Go {\\i1now please', 'Go {\\i1}now please'];
        yield 'a row left holding only its dash goes' => ["- Who is it?\n- {", '- Who is it?'];
        yield 'a block the source closed stays' => ['Where are you {going tonight}?', 'Where are you {going tonight}?'];
        yield 'an override block stays' => ['{\\an8}Where are you going?', '{\\an8}Where are you going?'];
    }

    #[DataProvider('strayBraces')]
    public function testRepairTextErrorsRepairsAStrayBraceAndKeepsTheWords(string $cue, string $fixed): void
    {
        self::assertSame([$fixed], $this->fixedCues([$cue], self::textOptions(restyle: false)));
    }

    /**
     * A brace repaired between two words, whose override block or tag a player draws with no
     * width, and the cue Repair Text Errors makes of it, which keeps the words apart.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function bracesBetweenWords(): iterable
    {
        yield 'an override tag closed right after a word keeps the space after its codes' => ['now{\\an8 go home', 'now{\\an8} go home'];
        yield 'an override tag closed right after a comma keeps the space after its codes' => ['Wait,{\\an8 there you are', 'Wait,{\\an8} there you are'];
        yield 'an override tag closed after a word and a space needs no second space' => ['Go {\\an8 now please', 'Go {\\an8}now please'];
        yield 'a closing brace before an override block between two words leaves a space' => ['Hello}{\\i1}world', 'Hello {\\i1}world'];
        yield 'a closing brace after a tag between two words leaves a space' => ['Hello<i>}world</i>', 'Hello<i> world</i>'];
        yield 'an opening brace before a tag between two words leaves a space' => ['Hello{<i>world</i>', 'Hello <i>world</i>'];
        yield 'an opening right-to-left brace between two words leaves a space' => ['שלום}{\\i1}עולם', 'שלום {\\i1}עולם'];
        yield 'an empty pair of brackets between two words leaves a space' => ['Hello[ ]there', 'Hello there'];
        yield 'an empty pair of right-to-left parentheses between two words leaves a space' => ['שלום( )עולם', 'שלום עולם'];
        yield 'a brace that closes an empty parenthesis between two words leaves a space' => ['Hello( }there', 'Hello there'];
    }

    #[DataProvider('bracesBetweenWords')]
    public function testRepairTextErrorsKeepsTwoWordsApartAroundARepairedBrace(string $cue, string $fixed): void
    {
        self::assertSame([$fixed], $this->fixedCues([$cue], self::textOptions(restyle: false)));
    }

    /**
     * A cue holding a half-written tag, an `<i` or a `</i` with no `>` of its own, before a later
     * `>`. A rule that removes or moves what stands between the two, as the restyle's removal of
     * an underline or a font tag, the space it writes before a bracket, or the repair of a stray
     * brace does, would join them into one tag, which a player hides with every letter inside it.
     * Each cue is one a fuzz test of hostile cues found, in both modes.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function halfWrittenTags(): iterable
    {
        $cues = [
            'the restyle removes an underline tag inside it' => '<u> <i( {\\i0} go {\\i0} > {\\an8} now',
            'the restyle removes a font tag and a bold tag inside it' => '</i <font color="red"> 42حالك <b> >',
            'a space written before a bracket completes it' => '<i[ there > there עולם',
            'the restyle removes an underline tag before its end' => '</i <u>>שלום كيفמה كيفHeyman שלום',
            'an underline tag removed inside italics' => '<i> <i <u> > كيف</i> كيف كيف حالك',
            'a right-to-left mark before it and a parenthesis moved' => "\u{200F}</i( [Ça > مرحبا",
            'a font tag removed before its end' => '</i -</font>> עולם Heyman now42',
            'a font tag removed before a run of words' => '<i <font color="red">Heyman Ça مرحبا > Speed עולם -',
            'a bold tag removed between it and its end' => "< </i</b>>\ngo> <u>",
            'a stray brace before it and a bold tag inside it' => '}{<i </b>[> there ,',
            'a right-to-left embedding before it' => "\"מה\u{202B} \"... <i[> מה",
            'two of them before underline tags' => 'עולם </i </i </u> <u> </u> Heyman Γεια >',
            'a bold tag and a bracket inside it' => '</i <b> (Γεια ] Hello >',
            'a line break and an underline tag inside it' => "</i\n- <u>. ♪ > <i> Hello",
            'a stray brace repaired inside it' => '} )xمرحبا كيف<i} >',
        ];
        foreach ([false, true] as $restyle) {
            foreach ($cues as $label => $cue) {
                yield $label . ($restyle ? ', with the restyle' : ', repairs only') => [$cue, $restyle];
            }
        }
    }

    #[DataProvider('halfWrittenTags')]
    public function testNoRepairOrRestyleJoinsAHalfWrittenTagIntoOneThatHidesLetters(string $cue, bool $restyle): void
    {
        $fixed = implode("\n", $this->fixedCues([$cue], self::textOptions($restyle)));

        self::assertSame([], self::lettersLost($cue, $fixed), $cue . ' => ' . $fixed);
    }

    /**
     * An override tag that nothing closes ends its codes at the first space, so the restyle's
     * removal of the space before an ellipsis or a decimal point, as in {\i1 ...42, would make the
     * number one of the codes, and the brace the repair closes it with would hide it. Each cue is
     * one a fuzz test of hostile cues found.
     *
     * @return iterable<string, array{string}>
     */
    public static function overrideTagsNothingCloses(): iterable
    {
        yield 'a number after an ellipsis' => ['{\\i1 ...42'];
        yield 'a number after an ellipsis before a word' => ['{\\i1 ...42 apples'];
        yield 'a number after an ellipsis between words' => ['Go {\\i1 ...42 now'];
        yield 'a position tag before an ellipsis' => ['{\\an8 ...2'];
        yield 'a font size before an ellipsis' => ['{\\fs20 ...42'];
        yield 'a decimal point' => ['{\\i1 .5 seconds'];
    }

    #[DataProvider('overrideTagsNothingCloses')]
    public function testTheRestyleMovesNoNumberIntoTheCodesOfAnOverrideTag(string $cue): void
    {
        $fixed = implode("\n", $this->fixedCues([$cue], self::textOptions(restyle: true)));

        self::assertSame([], self::lettersLost($cue, $fixed), $cue . ' => ' . $fixed);
    }

    /**
     * A font tag the restyle removes ends at its own `>`. A bare `<font>`, and a `<font` that no
     * `>` of its own closes, as in `<font there </b>`, each made the removal run on to a later `>`
     * and take every word in between. The last three cues are ones a fuzz of hostile cues found.
     *
     * @return iterable<string, array{string}>
     */
    public static function fontTagsBesideWords(): iterable
    {
        yield 'a font tag with no attribute' => ['<font>Hello</font> there'];
        yield 'a font tag with no attribute over two rows' => ["<font>Hello\nthere</font> now"];
        yield 'a font tag in capitals with no attribute' => ['<FONT>Hello</FONT> there'];
        yield 'a half-written font tag before a bold tag' => ['Look <font there </b> now'];
        yield 'a half-written font tag before a font tag' => ['2.5 Ça <font<font color="red"> Speed'];
        yield 'a half-written font tag before a strikeout tag' => ['<font</s> 1,000 now'];
    }

    #[DataProvider('fontTagsBesideWords')]
    public function testTheRestyleRemovesAFontTagWithoutTheWordsAfterIt(string $cue): void
    {
        $fixed = implode("\n", $this->fixedCues([$cue], self::textOptions(restyle: true)));

        self::assertSame([], self::lettersLost($cue, $fixed), $cue . ' => ' . $fixed);
    }

    public function testTheRestyleStillRemovesAWholeFontTag(): void
    {
        self::assertSame(
            ['Hello there.', 'Hello there.', "Hello\nthere now."],
            $this->fixedCues(['<font>Hello</font> there.', '<font color="red">Hello</font> there.', "<font face=\"Arial\">Hello\nthere</font> now."], self::textOptions(restyle: true)),
        );
    }

    /**
     * An override code whose values stand in parentheses, each in a closed block and in an
     * override tag nothing closes. The restyle's spacing wrote a space before the parenthesis and
     * after each comma, as in `{\pos (320,50)}` and `{\t (0,500, \frz360)}`, which changes the
     * code a player reads. A fuzz of every override code found each one.
     *
     * @return iterable<string, array{string, non-empty-string}>
     */
    public static function overrideCodesWithValues(): iterable
    {
        foreach (['\\pos(320,50)', '\\move(0,0,100,100,0,500)', '\\org(320,240)', '\\fad(200,200)', '\\fade(255,0,255,0,100,200,300)', '\\t(0,500,\\frz360)', '\\t(\\fs40)', '\\clip(0,0,320,240)', '\\iclip(m 0 0 l 100 0 100 100)'] as $code) {
            yield $code . ' in a block' => ['{' . $code . '}Hello there, now.', '{' . $code];
            yield $code . ' in a tag nothing closes' => ['{' . $code . ' Hello there, now.', '{' . $code];
        }
    }

    /** @param non-empty-string $code The code as the cue begins with it. */
    #[DataProvider('overrideCodesWithValues')]
    public function testTheRestyleLeavesTheValuesOfAnOverrideCodeAsTheyAre(string $cue, string $code): void
    {
        $fixed = implode("\n", $this->fixedCues([$cue], self::textOptions(restyle: true)));

        self::assertStringStartsWith($code, $fixed);
    }

    /**
     * An override block whose row break stands inside it, as a wrap at the comma of a position
     * leaves it. A player hides the block across the break, and the repair of a brace nothing
     * closes on its row broke it into `{\pos}(320,` and showed the values as words.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function overrideBlocksOverTwoRows(): iterable
    {
        $blocks = [
            '{\\pos(320,' . "\n" . '50)}',
            '{\\move(0,0,' . "\n" . '100,100)}',
            '{\\clip(m 0 0 l 100' . "\n" . '0 100 100)}',
            '{\\fade(255,0,255,' . "\n" . '0,100,200,300)}',
            '{\\an8\\pos(320,50)' . "\n" . '\\fad(200,200)}',
        ];
        foreach ($blocks as $block) {
            foreach ([false, true] as $restyle) {
                $label = str_replace("\n", ' + row break + ', $block) . ($restyle ? ', with the restyle' : ', repairs only');
                yield $label => [$block . 'Hello there, now.', $block, $restyle];
            }
        }
    }

    #[DataProvider('overrideBlocksOverTwoRows')]
    public function testNoRepairOrRestyleBreaksAnOverrideBlockOverTwoRows(string $cue, string $block, bool $restyle): void
    {
        $fixed = implode("\n", $this->fixedCues([$cue], self::textOptions($restyle)));

        self::assertStringContainsString($block, $fixed, $cue . ' => ' . $fixed);
        self::assertSame([], self::lettersLost($fixed, $cue), $cue . ' => ' . $fixed);
    }

    /**
     * An override tag nothing closes whose first code has a number in its name, as the colors and
     * the transparencies `\1c` to `\4c` and `\1a` to `\4a` have. The repair took the brace for one
     * that opens no tag and removed it, which left the codes on screen as text.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function overrideTagsWithANumberedCode(): iterable
    {
        yield 'a fourth color before words' => ['go {\\4a&H00& 1,000 now', 'go {\\4a&H00&}1,000 now'];
        yield 'a first color at the start' => ['{\\1c&HFFFFFF& Hello there', '{\\1c&HFFFFFF&}Hello there'];
        yield 'a second color with a transform' => ['{\\2c&H0000FF&\\t(0,500,\\frz360) Hello there', '{\\2c&H0000FF&\\t(0,500,\\frz360)}Hello there'];
        yield 'a third transparency after a code' => ['Go {\\i1\\3a&H80& now', 'Go {\\i1\\3a&H80&}now'];
    }

    #[DataProvider('overrideTagsWithANumberedCode')]
    public function testRepairTextErrorsClosesAnOverrideTagWhoseCodeHasANumberInItsName(string $cue, string $fixed): void
    {
        self::assertSame([$fixed], $this->fixedCues([$cue], self::textOptions(restyle: false)));
    }

    /**
     * Two words a player shows apart, with only an override block or a tag standing between them
     * and a space beside it. The restyle removed the space after an opening tag or before a
     * bracket, which a player then shows with the words joined, as `007<i>007` or
     * `Hello[laughs]`. Most cues are ones a fuzz of hostile cues found.
     *
     * @return iterable<string, array{string}>
     */
    public static function wordsApartAcrossMarkup(): iterable
    {
        yield 'a block before an italic tag and a font tag' => ['007{\\4a&H00&}<I> <font color="red"> 007'];
        yield 'a block before an italic tag' => ['Hello{\\an8}<i> world</i>'];
        yield 'a block before a bracket' => ['Hello{\\an8} [laughs]'];
        yield 'a block before a parenthesis' => ['Hello{\\an8} (laughs)'];
        yield 'two codes, the first closed by nothing' => ['Speed{\\kf50\\clip(0,0,320,240) {\\t(\\fs40)}go now'];
        yield 'a block before an italic tag and right-to-left words' => ['2.5{\\xshad2}<i> كيف there'];
        yield 'a block before an italic tag and a bold tag' => ['Hello{\\i1}<i> </b> world'];
        yield 'a code closed by nothing before a block' => ["x 1,000{\\t(0,500,\\frz360) {\\yshad2}1,000 now"];
        yield 'a block before an italic tag and a number with a leading dot' => ['42{\\an8}<i> .5 now</i>'];
        yield 'a block before an italic tag and a number after an ellipsis' => ['42{\\an8}<i> ...3:30 now</i>'];
    }

    #[DataProvider('wordsApartAcrossMarkup')]
    public function testTheRestyleKeepsTwoWordsApartWhenOnlyMarkupStandsBetweenThem(string $cue): void
    {
        $fixed = implode("\n", $this->fixedCues([$cue], self::textOptions(restyle: true)));

        self::assertCount(count(self::wordsApart($cue)), self::wordsApart($fixed), $cue . ' => ' . $fixed);
    }

    /**
     * An override tag nothing closes whose codes a word touches, whose values hold parentheses
     * inside parentheses, or whose values the cue ends inside, and the cue Repair Text Errors
     * makes of it. The repair took a word that touched a code with no number, as the Hello of
     * `{\kfHello`, for part of the code's name and hid it, closed a transform at its first
     * parenthesis and showed the rest as text, and left the values of a code the cue ends inside
     * on screen.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function overrideTagsOfEveryShape(): iterable
    {
        yield 'a karaoke code a word touches' => ['{\\kfHello there', '{\\kf}Hello there'];
        yield 'a bold code a word touches' => ['Wait {\\bHello there', 'Wait {\\b}Hello there'];
        yield 'a transform that holds a clip' => ['Go {\\t(0,500,\\clip(0,0,320,240)) now please', 'Go {\\t(0,500,\\clip(0,0,320,240))}now please'];
        yield 'a transform that holds a clip over two rows' => ["Go {\\t(0,500,\\clip(0,0,\n320,240)) now", "Go {\\t(0,500,\\clip(0,0,\n320,240))}now"];
        yield 'a position the cue ends inside' => ["Hello there\n{\\pos(320,", "Hello there\n{\\pos(320,}"];
        yield 'a color between two words with no space' => ['1,000{\\c&H00FF00&Hello there', '1,000{\\c&H00FF00&} Hello there'];
        yield 'a color between two words with no space, its number in its name' => ['now{\\1c&HFFFFFF&Hello there', 'now{\\1c&HFFFFFF&} Hello there'];
        yield 'an underline switch between a comma and a word with no space' => ['Wait,{\\u0go now', 'Wait,{\\u0} go now'];
    }

    #[DataProvider('overrideTagsOfEveryShape')]
    public function testRepairTextErrorsClosesAnOverrideTagOfEveryShapeAfterItsCodes(string $cue, string $fixed): void
    {
        self::assertSame([$fixed], $this->fixedCues([$cue], self::textOptions(restyle: false)));
    }

    /**
     * An override block whose row break stands right after its opening brace. A player hides
     * the block across the break, and the repair read its rows apart, removed both braces, and
     * showed the code as text.
     */
    public function testNoRepairBreaksAnOverrideBlockWhoseRowBreakFollowsItsBrace(): void
    {
        self::assertSame(["Hello {\n\\an8}world"], $this->fixedCues(["Hello {\n\\an8}world"], self::textOptions(restyle: false)));
    }

    /**
     * Two words a player shows apart with a brace that pairs with no other brace between them,
     * as text written by OCR holds. The restyle took such a brace for one side of an override
     * block and removed the space beside it, so `Hello }{ world` became `Hello}{world`, and with
     * Repair Text Errors on, which then removes the braces, `Wait!1,000`.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function wordsApartAcrossStrayBraces(): iterable
    {
        $cues = [
            'Hello }there',
            'Hello }{ world',
            'Wait! </u> }{ 1,000',
            "1,000 }{ \u{200F}Γεια",
            'Hello. }{</u> there',
            'Hello" }{ world',
            'Hello… }{<u> world',
        ];
        foreach ($cues as $cue) {
            yield $cue . ', with the repairs' => [$cue, true];
            yield $cue . ', without the repairs' => [$cue, false];
        }
    }

    #[DataProvider('wordsApartAcrossStrayBraces')]
    public function testTheRestyleKeepsTwoWordsApartWhenAStrayBraceStandsBetweenThem(string $cue, bool $repair): void
    {
        $fixed = implode("\n", $this->fixedCues([$cue], [...self::textOptions(restyle: true), 'normalize_text' => $repair]));

        self::assertCount(count(self::wordsApart($cue)), self::wordsApart($fixed), $cue . ' => ' . $fixed);
    }

    /**
     * A space before a number written with a leading dot, or with an ellipsis before it, which
     * the restyle removed as it removes a space before a period, so `a .45 caliber` read
     * `a.45 caliber`. The space before a period or a comma that ends a word still goes.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function spacesBeforeADot(): iterable
    {
        yield 'a caliber' => ['a .45 caliber', 'a .45 caliber'];
        yield 'half a point' => ['go .5', 'go .5'];
        yield 'a time after an ellipsis' => ['Ça ...3:30', 'Ça ...3:30'];
        yield 'a period that ends a sentence' => ['the end .', 'the end.'];
        yield 'a comma' => ['Hello , world', 'Hello, world'];
        yield 'a period before a word' => ['Hello . World', 'Hello. World'];
    }

    #[DataProvider('spacesBeforeADot')]
    public function testTheRestyleKeepsTheSpaceBeforeANumberWithALeadingDot(string $cue, string $fixed): void
    {
        self::assertSame([$fixed], $this->fixedCues([$cue], self::textOptions(restyle: true)));
    }

    /**
     * A cue whose first row starts with a line break code and a space, which Repair Text Errors
     * turns into a row that starts with a space. Wrap Long Lines then took that space for a part
     * of the row, and dividing by the length of what was left of it after trimming threw, so the
     * whole Fix stopped.
     */
    public function testWrapLongLinesWrapsARowThatALineBreakCodeAndASpaceOpen(): void
    {
        $cue = "\\N {\\clip(0,0,320,240)\\c&H00FF00&\\clip(0,0,320,240)} 1,000 {\\alpha&H80&} {\\4a&H00&\\a6\\an2}1,000 שלום{\\fscy80\\fsp2}";

        $fixed = implode("\n", $this->fixedCues([$cue], self::textOptions(restyle: false)));

        self::assertSame([], self::lettersLost($cue, $fixed), $fixed);
        self::assertStringStartsNotWith(' ', $fixed);
    }

    /**
     * A number below one cue's text among many is one a player shows. Repair Text Errors took
     * away a last row holding only a number within 5 of the cue's own, so cue 42 reading `Ça`
     * over `42`, a cue the fuzz of hostile cues wrote, lost the 42.
     */
    public function testANumberBelowOneCueAmongManyStays(): void
    {
        $cues = array_map(static fn(int $n): string => 'Line ' . $n, range(1, 50));
        $cues[41] = "Ça\n42";

        $fixed = $this->fixedCues($cues, [...self::textOptions(restyle: false), 'clean_first' => false]);

        self::assertSame("Ça\n42", $fixed[41]);
    }

    /** A subtitle that carries its cue numbers below the text of every cue loses each of them. */
    public function testTheCueNumbersBelowEveryCueAreRemoved(): void
    {
        $cues = array_map(static fn(int $n): string => "Line\n" . $n, range(1, 10));

        $fixed = $this->fixedCues($cues, [...self::textOptions(restyle: false), 'clean_first' => false]);

        self::assertSame(array_fill(0, 10, 'Line'), $fixed);
    }

    public function testRestyleKeepsEveryRowOfARepeatedLine(): void
    {
        self::assertSame(['No! No! No!'], $this->fixedCues(["No!\nNo!\nNo!"], self::textOptions(restyle: true)));
    }

    /**
     * Every subtitle the sweep reads: each fixture, and the cases in one subtitle.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function subtitles(): iterable
    {
        $root = dirname(__DIR__, 5);
        $cases = self::srt(self::CASES);
        foreach ([false, true] as $restyle) {
            $label = $restyle ? 'with the restyle' : 'repairs only';
            yield 'the cases, ' . $label => ['cases.en.srt', $cases, $restyle];
            foreach (self::FIXTURE_GLOBS as $glob) {
                foreach (glob($root . '/' . $glob) ?: [] as $path) {
                    yield basename($path) . ', ' . $label => [basename($path), (string) file_get_contents($path), $restyle];
                }
            }
        }
    }

    #[DataProvider('subtitles')]
    public function testNoRepairOrRestyleLeavesFewerWordsOnScreen(string $name, string $text, bool $restyle): void
    {
        $result = $this->preview()->fromText($text, $name, self::textOptions($restyle));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $data = $result->getValue();

        $lost = [];
        foreach ($data['groups'] as $group) {
            $before = implode("\n", array_map(static fn(int $at): string => $data['before']->cues[$at]->markup, $group->before));
            $after = implode("\n", array_map(static fn(int $at): string => $data['after']->cues[$at]->markup, $group->after));
            if (self::wordsOnScreen($after) < self::wordsOnScreen($before) || self::dashRows($after) > self::dashRows($before)) {
                $lost[] = $before . ' => ' . $after;
            }
        }

        self::assertSame([], $lost);
    }

    /**
     * The task defaults with only the two text options deciding the text, and every option that
     * removes text, cleans, merges, or splits off.
     *
     * @return array<string, mixed>
     */
    private static function textOptions(bool $restyle): array
    {
        return [
            ...FixBuiltInPresets::STANDARD,
            'clean_first'    => false,
            'normalize_text' => true,
            'restyle_text'   => $restyle,
            'repair_timing'  => false,
        ];
    }

    /**
     * The words a player shows of a cue's markup. An escape code reads as its character, an
     * override block or a tag shows nothing and takes no width, so two words it stands between
     * read as one, and the codes of an override tag that nothing closes are no words.
     */
    private static function wordsOnScreen(string $markup): int
    {
        $text = html_entity_decode($markup, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace(['/\{[^}]*\}|<[^>]*>/u', '/\\\\[a-z]+[^\s\\\\{}]*/iu'], ['', ' '], $text);

        return (int) preg_match_all('/[\p{L}\p{N}]+/u', $text);
    }

    /**
     * The letters and digits a player shows of one markup that the other does not show, in either
     * case, because the restyle may change the case of a letter. A player hides an override block
     * and an italic, bold, underline, strikeout, or font tag, with whatever its `<` and `>` hold,
     * and shows a `<` that starts no such tag as it is written.
     *
     * @return list<string>
     */
    private static function lettersLost(string $before, string $after): array
    {
        $left = self::lettersShown($after);
        $lost = [];
        foreach (self::lettersShown($before) as $letter) {
            $at = array_search($letter, $left, true);
            if ($at === false) {
                $lost[] = $letter;
            } else {
                unset($left[$at]);
            }
        }

        return $lost;
    }

    /** @return list<string> */
    private static function lettersShown(string $markup): array
    {
        $text = html_entity_decode($markup, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace(['/\{[^}]*\}|<\/?(?:[ibus]|font)(?:\s[^<>]*)?>/iu', '/\\\\[a-z]+[^\s\\\\{}]*/iu'], ['', ' '], $text);
        preg_match_all('/[\p{L}\p{N}]/u', mb_strtolower($text), $letters);

        return $letters[0];
    }

    /**
     * The runs of text a player shows with a space between them, each holding a letter or a
     * digit, in either case. An override block, the codes of an override tag nothing closes, and
     * a tag take no width, and a line break code or a hard space parts two runs.
     *
     * @return list<string>
     */
    private static function wordsApart(string $markup): array
    {
        $text = (string) preg_replace(['/\{[^{}]*\}|\{\\\\[^\s{}]*|<\/?(?:[ibus]|font)(?:\s[^<>]*)?>/iu', '/\\\\[Nnh]/'], ['', ' '], $markup);
        $runs = preg_split('/\s+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($runs, static fn(string $run): bool => preg_match('/[\p{L}\p{N}]/u', $run) === 1));
    }

    /** How many rows of a cue's markup hold only a dialogue dash. */
    private static function dashRows(string $markup): int
    {
        return (int) preg_match_all('/^\h*-\h*$/m', $markup);
    }

    /**
     * The text of each cue after the fix.
     *
     * @param list<string> $cues
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private function fixedCues(array $cues, array $options): array
    {
        $result = $this->preview()->fromText(self::srt($cues), 'show.en.sdh.srt', $options);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return array_map(static fn($cue): string => $cue->markup, array_values($result->getValue()['after']->cues));
    }

    /**
     * Cues four seconds apart, each shown for three seconds.
     *
     * @param list<string> $cues
     */
    private static function srt(array $cues): string
    {
        $text = '';
        foreach ($cues as $i => $cue) {
            $start = 1 + $i * 4;
            $text .= ($i + 1) . "\n" . sprintf('00:%02d:%02d,000 --> 00:%02d:%02d,000', intdiv($start, 60), $start % 60, intdiv($start + 3, 60), ($start + 3) % 60) . "\n" . $cue . "\n\n";
        }

        return $text;
    }

    private function preview(): FixPreview
    {
        if ($this->preview === null) {
            $config = self::createStub(Config::class);
            $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
            $this->preview = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
        }

        return $this->preview;
    }
}
