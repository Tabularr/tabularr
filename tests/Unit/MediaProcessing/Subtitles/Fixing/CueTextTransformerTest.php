<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\CueTextTransformer;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Characterization tests for the cue text rewriting rules.
 *
 * Like {@see CueAnalyzerTest}, these pin current behavior rather than assert
 * correctness -- the rules came out of SrtLine untouched, and the SubFixer goldens are what
 * proved the move changed nothing. These tests exist because the goldens can only say
 * "the whole file still matches"; they cannot say *which* rule did what. Now that each
 * rule is reachable on its own, a future change that breaks one gets a named failure
 * instead of a 500-line diff.
 *
 * `transform()` applies the whole catalog in order, so an input here is subject to
 * every rule, not just the one under test -- the assertions below account for that
 * where it matters (see the dash-dialog cases).
 */
final class CueTextTransformerTest extends TestCase
{
    /** @var ConsoleReportPrinter&Stub */
    private ConsoleReportPrinter $printer;

    private FixReportCollector $reports;
    private SubFixerOptions $config;
    private CueTextTransformer $transformer;

    /** @var SrtLine&Stub */
    private SrtLine $line;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();
        // Real, not mocked: fixOpenCloseSymbols() leans on isOdd() to decide whether a
        // symbol is unbalanced, and a mock returning false would silently disable every
        // note/quote branch below.
        $utils = new SubFixerTextTools($this->config);
        $this->printer = self::createStub(ConsoleReportPrinter::class);
        $this->reports = new FixReportCollector();
        $this->transformer = new CueTextTransformer($utils, $this->printer, $this->reports);
        $this->line = self::createStub(SrtLine::class);
    }

    #[DataProvider('unicodeCueRewrites')]
    public function testNormalizationPreservesUnicodeAndPositioning(string $input, string $expected): void
    {
        self::assertSame($expected, $this->transform($input));
    }

    /** @return iterable<string, array{string, string}> */
    public static function unicodeCueRewrites(): iterable
    {
        yield 'positioned RTL spacing' => ['{\an8}<i>שלום  עולם</i>', '{\an8}<i>שלום עולם</i>'];
        yield 'combining accent spacing' => ["<i>Cafe\u{0301}  noir</i>", "<i>Cafe\u{0301} noir</i>"];
        yield 'nested tags' => ['<i>שלום <i>עולם</i> שוב</i>', '<i>שלום עולם שוב</i>'];
    }

    public function testMissingOpeningQuoteFollowsThePositioningCode(): void
    {
        self::assertSame('{\an8}"<i>שלום"</i>', $this->fixSymbols('{\an8}<i>שלום"</i>'));
    }

    public function testMissingClosingQuoteStaysInsideItalicsBeforeTheMusicalNote(): void
    {
        self::assertSame('<i>"La la"</i> ♪', $this->fixSymbols('<i>"La la</i> ♪'));
    }

    private function transform(string $text): string
    {
        return $this->transformer->transform($this->line, $text, $this->config);
    }

    public function testFixesHyphenatedInLaw(): void
    {
        $this->assertSame('my mother-in-law', $this->transform('my mother- in-law'));
    }

    public function testCollapsesDoubledSingleQuotesIntoADoubleQuote(): void
    {
        $this->assertSame('He said "hi"', $this->transform("He said ''hi''"));
    }

    public function testStripsLeadingComma(): void
    {
        $this->assertSame('Hello', $this->transform(', Hello'));
    }

    public function testCollapsesDoubleSpaces(): void
    {
        $this->assertSame('a b', $this->transform('a  b'));
    }

    public function testRemovesEmptyItalicTags(): void
    {
        $this->assertSame('Hello', $this->transform('<i></i>Hello'));
    }

    public function testCollapsesRepeatedMusicalNotes(): void
    {
        $this->assertSame('♪ La la', $this->transform('♪♪ La la'));
    }

    /**
     * A bracket or a parenthesis typed again just before its closing one is the typo, and not a
     * pair around nothing, so the stray opening one goes and the closing one stays, as in cue 407
     * of the Last Hit subtitle a user fixed. Its mirror, a stray closing one typed just after
     * the opening one, goes the same way, and a pair around nothing that nothing else needs goes
     * whole.
     */
    #[DataProvider('emptyPairs')]
    public function testAPairAroundNothingNeverTakesTheClosingBracketTheSourceNeeds(string $input, string $expected): void
    {
        self::assertSame($expected, $this->transform($input));
        self::assertSame($expected, $this->repairOnly($input), 'Repair Text Errors alone does the same.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function emptyPairs(): iterable
    {
        yield 'a stray opening bracket before the closing one' => ['[tense orchestral music[]', '[tense orchestral music]'];
        yield 'a stray opening parenthesis before the closing one' => ['(laughing()', '(laughing)'];
        yield 'a stray opening bracket after a space' => ['[door creaks []', '[door creaks]'];
        yield 'a stray bracket on the second line of a cue' => ["[tense\nmusic[]", "[tense\nmusic]"];
        yield 'a stray closing bracket after the opening one' => ['[]tense orchestral music]', '[tense orchestral music]'];
        yield 'a pair around nothing between words' => ['Hello [] there', 'Hello there'];
        yield 'a pair around nothing after a closed pair' => ['[music] () Hello', '[music] Hello'];
    }

    /**
     * No rule leaves a bracket or a parenthesis open that the source closed: a doubled closing
     * parenthesis that closes two parentheses stays, and a doubled bracket around one word still
     * becomes one.
     */
    #[DataProvider('nestedBrackets')]
    public function testNoRuleLeavesABracketOpenThatTheSourceClosed(string $input, string $expected): void
    {
        self::assertSame($expected, $this->transform($input));
    }

    /** @return iterable<string, array{string, string}> */
    public static function nestedBrackets(): iterable
    {
        yield 'nested parentheses' => ['(sighs (quietly))', '(sighs (quietly))'];
        yield 'nested brackets' => ['[music [faint]]', '[music [faint]]'];
        yield 'a doubled pair of brackets' => ['[[music]]', '[music]'];
        yield 'a doubled opening bracket' => ['[[music]', '[music]'];
        yield 'a doubled closing parenthesis' => ['(music))', '(music)'];
    }

    /**
     * A closing note and the opening note of the next song stay two notes, so the cue keeps a note
     * at each end of both songs, and a note typed twice at the start or the end of a song is one.
     */
    #[DataProvider('noteRuns')]
    public function testANoteThatClosesASongAndOneThatOpensTheNextStayTwo(string $input, string $expected): void
    {
        self::assertSame($expected, $this->transform($input));
    }

    /** @return iterable<string, array{string, string}> */
    public static function noteRuns(): iterable
    {
        yield 'two songs with a space between' => ['♪ First song ♪ ♪ Second song ♪', '♪ First song ♪ ♪ Second song ♪'];
        yield 'two songs written together' => ['♪ First song ♪♪ Second song ♪', '♪ First song ♪ ♪ Second song ♪'];
        yield 'a note typed twice at the end' => ['♪ La la ♪♪', '♪ La la ♪'];
        yield 'a note typed twice at the start of the second line' => ["♪ La la ♪\n♪♪ Da da ♪", "♪ La la ♪\n♪ Da da ♪"];
    }

    private function repairOnly(string $text): string
    {
        return $this->transformer->transform($this->line, $text, new SubFixerOptions(['restyle-text' => 0]));
    }

    public function testCollapsesOverlongEllipsis(): void
    {
        $this->assertSame('Wait...', $this->transform('Wait.....'));
    }

    public function testMovesPunctuationInsideClosingTag(): void
    {
        $this->assertSame('<i>Hello.</i>', $this->transform('<i>Hello</i>.'));
    }

    public function testAddsSpaceAfterDialogDashesOnBothLines(): void
    {
        $this->assertSame("- Yes.\n- No.", $this->transform("-Yes.\n-No."));
    }

    /**
     * A lone leading dash is added by the dash-dialog rule and then removed again by
     * the single-line-dialog rule, because with only one speaker there is no dialog to
     * mark. Two rules in the catalog canceling out is easy to mistake for a bug, so it
     * is pinned here.
     */
    public function testStripsTheDialogDashFromASingleSpeakerLine(): void
    {
        $this->assertSame('Yes.', $this->transform('-Yes.'));
    }

    public function testRemovesLinesThatAreOnlySymbols(): void
    {
        $this->assertSame('', $this->transform('###'));
    }

    public function testKeepsALineThatIsOnlyAMusicalNote(): void
    {
        $this->assertSame('♪', $this->transform('♪'));
    }

    public function testCollapsesDoubleAn8Tags(): void
    {
        $this->assertSame('{\an8}Hello', $this->transform('{\an8}{\an8}Hello'));
    }

    public function testRemovesSpaceBeforePunctuation(): void
    {
        $this->assertSame('Hello!', $this->transform('Hello !'));
    }

    private function fixSymbols(string $text, string $cleanKeepNotes = ''): string
    {
        return $this->transformer->fixOpenCloseSymbols($this->line, $text, $cleanKeepNotes, '/tmp/example.srt', $this->config);
    }

    public function testClosesAnUnbalancedOpeningBracket(): void
    {
        $this->assertSame('[DOOR CREAKS]', $this->fixSymbols('[DOOR CREAKS'));
    }

    public function testOpensAnUnbalancedClosingBracket(): void
    {
        $this->assertSame('[DOOR CREAKS]', $this->fixSymbols('DOOR CREAKS]'));
    }

    /**
     * A brace typed for a bracket or a parenthesis, as in `{Heyman]`, already pairs the symbol on
     * the other side, so the restyle adds no second bracket at the far end of the cue. Turning the
     * brace into the bracket is the repair's choice, and the restyle alone leaves the cue as it is.
     */
    #[DataProvider('bracketsPairedByAStrayBrace')]
    public function testTheRestyleAddsNoBracketThatAStrayBracePairs(string $input): void
    {
        $restyleOnly = new SubFixerOptions(['normalize-text' => 0]);
        $rules = [];

        $fixed = $this->transformer->fixOpenCloseSymbols($this->line, $input, '', '/tmp/example.srt', $restyleOnly, $rules);

        $this->assertSame($input, $fixed);
        $this->assertSame([], $rules);
    }

    /** @return iterable<string, array{string}> */
    public static function bracketsPairedByAStrayBrace(): iterable
    {
        yield 'a brace before a closing bracket' => ["- As much of a running start as you can.\n- {Heyman] ISpeed. Hit him like ISpeed."];
        yield 'a brace before a closing parenthesis' => ["{sighs) I can't do this anymore."];
        yield 'a closing brace after an opening bracket' => ['[Heyman} ISpeed.'];
        yield 'a closing brace after an opening parenthesis' => ['(sighs} Not again.'];
    }

    public function testABracketAnAssTagStandsBeforeIsStillOpened(): void
    {
        $restyleOnly = new SubFixerOptions(['normalize-text' => 0]);

        $fixed = $this->transformer->fixOpenCloseSymbols($this->line, '{\an8}DOOR CREAKS]', '', '/tmp/example.srt', $restyleOnly);

        $this->assertSame('{\an8}[DOOR CREAKS]', $fixed);
    }

    public function testClosesAnUnbalancedItalicTag(): void
    {
        $this->assertSame('<i>Hello</i>', $this->fixSymbols('<i>Hello'));
    }

    public function testClosesAnUnbalancedQuoteAtTheStart(): void
    {
        $this->assertSame('"Hello"', $this->fixSymbols('"Hello'));
    }

    public function testKeepsBalancedSymbolsUntouched(): void
    {
        $this->assertSame('(Hello) [There] "You"', $this->fixSymbols('(Hello) [There] "You"'));
    }

    /**
     * The note branches test `$textCleanKeepNotes`, which is a snapshot taken before
     * this pass ran -- passing text that disagrees with it is what the real pipeline
     * does once an earlier symbol in the loop has already rewritten the cue.
     */
    public function testClosesASingleLeadingMusicalNote(): void
    {
        $this->assertSame('♪ La la ♪', $this->fixSymbols('♪ La la', '♪ La la'));
    }

    public function testOpensASingleTrailingMusicalNote(): void
    {
        $this->assertSame('♪ La la ♪', $this->fixSymbols('La la ♪', 'La la ♪'));
    }

    public function testOpeningMusicalNoteFollowsPositioningAndItalicTags(): void
    {
        $input = '{\an8}<i>Sing along ♪</i>';
        self::assertSame('{\an8}<i>♪ Sing along ♪</i>', $this->fixSymbols($input, $input));
    }

    public function testOpeningMusicalNoteFollowsThePositioningTag(): void
    {
        $input = '{\an8}Sing along ♪';
        self::assertSame('{\an8}♪ Sing along ♪', $this->fixSymbols($input, $input));
    }

    public function testOpeningMusicalNoteStaysInsideUnpositionedItalics(): void
    {
        $input = '<i>Sing along ♪</i>';
        self::assertSame('<i>♪ Sing along ♪</i>', $this->fixSymbols($input, $input));
    }

    /**
     * Collects everything the transformer hands to the printer. The printer is a mock,
     * so nothing reaches stdout; what it was *asked* to print is the observable.
     *
     * @return \Closure(): string reads back everything written so far
     */
    private function captureWrites(): \Closure
    {
        $written = '';
        $this->printer->method('write')->willReturnCallback(
            function (string $text) use (&$written): void {
                $written .= $text;
            },
        );

        // by-reference: an arrow fn would capture $written by value, i.e. '' forever.
        return static function () use (&$written): string {
            return (string) $written;
        };
    }

    public function testFilesAnUnfixableSingleNoteInTheReport(): void
    {
        $this->printer->method('warningHeader')->willReturn('HEADER' . PHP_EOL);
        $this->printer->method('color')->willReturn('');
        $printed = $this->captureWrites();

        $result = $this->fixSymbols('La ♪ la', 'La ♪ la');

        $this->assertSame('La ♪ la', $result, 'An unfixable cue is reported, not rewritten.');
        $this->assertStringContainsString('HEADER', $printed());
        $this->assertStringContainsString('example.srt', $this->reports->sections()['Unfixable'] ?? '');
    }

    /**
     * The report must show the cue as it stands *now*, not as the line still holds it.
     * The transformer threads the working text as a local and only hands it back at the
     * end, so an implementation that read the text off the `SrtLine` would print a stale
     * cue. `$line->getText()` is deliberately stubbed to something impossible here: if it
     * ever shows up in the output, that regression is back.
     */
    public function testTheUnfixableReportPrintsTheLiveTextNotTheLinesStaleCopy(): void
    {
        $this->line->method('getText')->willReturn('STALE-TEXT-FROM-LINE');
        $this->printer->method('warningHeader')->willReturn('');
        $this->printer->method('color')->willReturn('');
        $printed = $this->captureWrites();

        // The opening '(' is balanced first, so by the time the note branch reports, the
        // working text already differs from anything the line could hand back.
        $this->fixSymbols('(La ♪ la', '(La ♪ la');

        $this->assertStringNotContainsString('STALE-TEXT-FROM-LINE', $printed());
        $this->assertStringContainsString('(La ♪ la)', $printed());
    }
}
