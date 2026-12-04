<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Parsing;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\Formatting\AssFormattingPolicy;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class AssParsingRuleTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;
    private StringUtils $stringUtils;
    private SubtitleLineFactory $lineFactory;
    private AssParsingRule $rule;

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);

        $this->stringUtils = new StringUtils($this->logger);
        $this->lineFactory = new SubtitleLineFactory();
        $this->rule = new AssParsingRule($this->lineFactory, $this->stringUtils);
    }

    /** Each row of a header used to copy all the rows before it. */
    public function testALongHeaderIsReadInOnePass(): void
    {
        $started = hrtime(true);
        $file = $this->createFile(str_repeat("; a\n", 600_000));

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());
        $this->assertSame(600_000 * 4, strlen($file->getHeader()));
        $this->assertLessThan(20.0, (hrtime(true) - $started) / 1e9);
    }

    public function testMoreRowsThanAnySubtitleHoldsIsAParseFailure(): void
    {
        $result = $this->rule->parseFile($this->createFile(str_repeat("\n", 1_000_001)));

        $this->assertTrue($result->isParsingFailure());
        $this->assertStringContainsString('Too many rows', $result->getMessage());
    }

    public function testMoreCuesThanAnySubtitleHoldsIsAParseFailure(): void
    {
        $result = $this->rule->parseFile($this->createFile($this->assWithDialogue(
            "Format: Start, End, Text\n" . str_repeat("Dialogue: 0:00:01.00,0:00:02.00,a\n", SettingsRegistry::SUBTITLE_MAX_CUES + 1),
        )));

        $this->assertTrue($result->isParsingFailure());
        $this->assertStringContainsString('Too many cues', $result->getMessage());
    }

    public function testTextKeepsItsCommas(): void
    {
        $file = $this->createFile($this->assWithDialogue("Format: Start, End, Text\nDialogue: 0:00:01.00,0:00:02.00,One, two,, three\n"));

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());
        $this->assertSame('One, two,, three', $file->getLines()[0]->getText());
    }

    // Basic dialogue parsing

    public function testParseFileParsesSingleDialogueLine(): void
    {
        $ass = $this->assWithDialogue(
            "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.50,Default,,0,0,0,,Hello world\n",
        );

        $file = $this->createFile($ass);
        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $lines = $file->getLines();
        $this->assertCount(1, $lines);
        $this->assertSame('Hello world', $lines[0]->getText());
        $this->assertSame(1.0, $lines[0]->getStartTime());
        $this->assertSame(2.5, $lines[0]->getEndTime());
        $this->assertSame('Default', $lines[0]->getStyle());
    }

    public function testParseFileParsesMultipleDialogueLines(): void
    {
        $ass = $this->assWithDialogue(
            "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,First\n"
            . "Dialogue: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,Second\n",
        );

        $file = $this->createFile($ass);
        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $lines = $file->getLines();
        $this->assertCount(2, $lines);
        $this->assertSame('First', $lines[0]->getText());
        $this->assertSame('Second', $lines[1]->getText());
    }

    // Index assignment

    public function testParseFileAssignsSequentialIndices(): void
    {
        $ass = $this->assWithDialogue(
            "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,A\n"
            . "Dialogue: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,B\n"
            . "Dialogue: 0,0:00:05.00,0:00:06.00,Default,,0,0,0,,C\n",
        );

        $file = $this->createFile($ass);
        self::assertSucceeded($this->rule->parseFile($file));

        $lines = $file->getLines();
        $this->assertSame(1, $lines[0]->getIndex());
        $this->assertSame(2, $lines[1]->getIndex());
        $this->assertSame(3, $lines[2]->getIndex());
    }

    // Header / Footer extraction

    public function testParseFileExtractsHeaderBeforeEvents(): void
    {
        $ass = "[Script Info]\nTitle: Test\n\n[V4+ Styles]\nFormat: Name, Fontname\nStyle: Default,Arial\n\n"
            . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n";

        $file = $this->createFile($ass);
        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $this->assertStringContainsString('[Script Info]', $file->getHeader());
        $this->assertStringContainsString('[V4+ Styles]', $file->getHeader());
        $this->assertStringNotContainsString('[Events]', $file->getHeader());
    }

    public function testParseFileExtractsFooterAfterEvents(): void
    {
        $ass = "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n"
            . "\n[Fonts]\nfontname: Arial\n";

        $file = $this->createFile($ass);
        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $this->assertStringContainsString('[Fonts]', $file->getFooter());
    }

    // Event header

    public function testParseFileCapturesEventHeader(): void
    {
        $ass = $this->assWithDialogue(
            "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n",
        );

        $file = $this->createFile($ass);
        self::assertSucceeded($this->rule->parseFile($file));

        $this->assertStringContainsString('Format:', $file->getEventHeader());
    }

    // Text with commas

    public function testParseFilePreservesCommasInText(): void
    {
        $ass = $this->assWithDialogue(
            "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello, world!\n",
        );

        $file = $this->createFile($ass);
        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $line = $file->getLines()[0];
        $this->assertSame('Hello, world!', $line->getText());
    }

    // Original lines cloning

    public function testParseFileCreatesOriginalLineClones(): void
    {
        $ass = $this->assWithDialogue(
            "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Original text\n",
        );

        $file = $this->createFile($ass);
        self::assertSucceeded($this->rule->parseFile($file));

        $originalLines = $file->getOriginalLines();
        $this->assertCount(1, $originalLines);
        $this->assertSame('Original text', $originalLines[0]->getText());
        $this->assertNotSame($file->getLines()[0], $originalLines[0]);
    }

    // Full line capture

    public function testParseFileCapturesFullLine(): void
    {
        $ass = $this->assWithDialogue(
            "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n",
        );

        $file = $this->createFile($ass);
        self::assertSucceeded($this->rule->parseFile($file));

        $line = $file->getLines()[0];
        $this->assertStringContainsString('Dialogue:', $line->getFullLine());
    }

    // Contents cleared

    public function testParseFileClearsContents(): void
    {
        $ass = $this->assWithDialogue(
            "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n",
        );

        $file = $this->createFile($ass);
        self::assertSucceeded($this->rule->parseFile($file));

        $this->assertEmpty($file->getContents());
    }

    // Empty events section

    public function testParseFileHandlesEventsWithoutDialogue(): void
    {
        $ass = "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";

        $file = $this->createFile($ass);
        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(0, $file->getLines());
    }

    // Helpers

    /** A note in [Events] is rewritten before the event it stood before, and a blank line keeps the next section apart. */
    public function testANoteInTheEventsAndTheBlankLineBeforeTheNextSectionSurviveARewrite(): void
    {
        $ass = "[Script Info]\nTitle: Test\n\n[Events]\nFormat: Layer, Start, End, Text\n"
            . "; Timed by someone\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Hello\n"
            . "; Part two\n"
            . "Dialogue: 0,0:00:03.00,0:00:04.00,Removed\n"
            . "Dialogue: 0,0:00:05.00,0:00:06.00,There\n"
            . "; The end\n"
            . "\n[Fonts]\nfontname: Arial\n";
        $file = $this->createFile($ass);
        $this->assertTrue($this->rule->parseFile($file)->isSuccess());
        $file->removeLine($file->getLines()[1]);

        $this->assertTrue((new AssFormattingPolicy($this->stringUtils))->formatToTarget($file)->isSuccess());

        $this->assertSame(
            "[Script Info]\nTitle: Test\n\n[Events]\nFormat: Layer, Start, End, Text\n"
            . "; Timed by someone\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Hello\n"
            . "; Part two\n"
            . "Dialogue: 0,0:00:05.00,0:00:06.00,There\n"
            . "; The end\n"
            . "\n[Fonts]\nfontname: Arial\n",
            $file->getContents(),
        );
    }

    private function assWithDialogue(string $eventsSection): string
    {
        return "[Script Info]\nTitle: Test\n\n[V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
            . "Style: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,2,2,2,10,10,10,1\n\n"
            . "[Events]\n"
            . $eventsSection;
    }

    private function createFile(string $contents): SubtitleFile
    {
        $path = $this->createTemporaryFile('ass', 'ass.tmp');
        $path .= '.ass';
        $file = new SubtitleFile($path, new SubtitleCleanerFileData());
        $file->setContents($contents);
        return $file;
    }

    // Header and footer, exactly

    /**
     * The header is every line before `[Events]`, in order, one per line, with exactly one
     * trailing newline. `assertStringContainsString('[Script Info]')` said nothing about
     * order, separators or the trailing `rtrim()`. So reversing the accumulation, dropping
     * the `"\n"`, or dropping the `rtrim()` all escaped, and every one of them changes the
     * file `AssFormattingPolicy` writes back.
     */
    public function testTheHeaderIsTheLinesBeforeEventsInOrder(): void
    {
        $ass = "[Script Info]\nTitle: Test\n\n[V4+ Styles]\nStyle: Default,Arial\n\n"
            . "[Events]\nFormat: Layer, Start, End, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Hello\n";

        $file = $this->createFile($ass);
        $this->assertTrue($this->rule->parseFile($file)->isSuccess());

        $this->assertSame(
            "[Script Info]\nTitle: Test\n\n[V4+ Styles]\nStyle: Default,Arial\n",
            $file->getHeader(),
        );
    }

    /** The footer is every line from the first section AFTER `[Events]`, same shape. */
    public function testTheFooterIsTheLinesAfterTheEventsSectionInOrder(): void
    {
        $ass = "[Events]\nFormat: Layer, Start, End, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Hello\n"
            . "\n[Fonts]\nfontname: Arial\n\n[Graphics]\n";

        $file = $this->createFile($ass);
        $this->assertTrue($this->rule->parseFile($file)->isSuccess());

        $this->assertSame("[Fonts]\nfontname: Arial\n\n[Graphics]\n", $file->getFooter());
        $this->assertSame("\n", $file->getHeader());
    }

    /**
     * A blank line inside the header is kept. An ASS file's sections are separated by
     * them, and swallowing one merges two sections when the file is written back.
     */
    public function testBlankLinesInsideTheHeaderSurvive(): void
    {
        $ass = "[Script Info]\n\n\nTitle: Test\n[Events]\nFormat: Layer, Start, End, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Hello\n";

        $file = $this->createFile($ass);
        $this->assertTrue($this->rule->parseFile($file)->isSuccess());

        $this->assertSame("[Script Info]\n\n\nTitle: Test\n", $file->getHeader());
    }

    /** The `Format:` line is captured verbatim, including its `Format: ` prefix. */
    public function testTheEventHeaderIsTheFormatLineVerbatim(): void
    {
        $format = 'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text';
        $file = $this->createFile($this->assWithDialogue(
            $format . "\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n",
        ));

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());
        $this->assertSame($format, $file->getEventHeader());
    }

    // The `Format:` line's own guards

    /**
     * `substr($fileLine, 7)` skips exactly `'Format:'`; one character either way leaves a
     * colon on the first field name or eats its first letter, and the field lookups that
     * follow are `array_search()` by exact name.
     */
    public function testTheFormatPrefixIsSkippedExactly(): void
    {
        $file = $this->createFile($this->assWithDialogue(
            "Format: Layer, Start, End, Text\nDialogue: 0,0:00:07.00,0:00:08.00,Hello\n",
        ));

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());
        $this->assertSame(7.0, $file->getLines()[0]->getStartTime());
        $this->assertSame(8.0, $file->getLines()[0]->getEndTime());
        $this->assertSame('Hello', $file->getLines()[0]->getText());
    }

    /**
     * `Start` and `End` are read by name out of the map of fields BEFORE `Text`, so each
     * has to be present and ahead of it. A `Format:` line that omits one, or lists it after
     * `Text`, is a typed failure rather than a null handed to a `string` parameter.
     *
     * @param non-empty-string $format
     */
    #[DataProvider('badFormatLineProvider')]
    public function testAFormatLineMissingARequiredFieldIsRefused(string $format, string $named): void
    {
        $file = $this->createFile($this->assWithDialogue(
            $format . "\nDialogue: 0,0:00:01.00,0:00:02.00,Hello\n",
        ));

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isParsingFailure());
        $this->assertStringContainsString($named, $result->getMessage());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function badFormatLineProvider(): array
    {
        return [
            'no Text'          => ['Format: Layer, Start, End', 'Text'],
            'no Start'         => ['Format: Layer, End, Text', 'Start'],
            'no End'           => ['Format: Layer, Start, Text', 'End'],
            'Start after Text' => ['Format: Layer, End, Text, Start', 'Start'],
            'End after Text'   => ['Format: Layer, Start, Text, End', 'End'],
        ];
    }

    /**
     * An event line with fewer fields than the format promises is refused, and the count it
     * needs is "one more than the fields before Text". The Text field itself.
     */
    public function testAnEventLineShorterThanItsFormatIsRefused(): void
    {
        $file = $this->createFile($this->assWithDialogue(
            "Format: Layer, Start, End, Style, Text\nDialogue: 0,0:00:01.00,0:00:02.00\n",
        ));

        $result = $this->rule->parseFile($file);

        $this->assertTrue($result->isParsingFailure());
        $this->assertStringContainsString('Dialogue: 0,0:00:01.00,0:00:02.00', $result->getMessage());
    }

    /** Exactly as many fields as the format promises is enough, and Text may be empty. */
    public function testAnEventLineWithExactlyEnoughFieldsIsAccepted(): void
    {
        $file = $this->createFile($this->assWithDialogue(
            "Format: Layer, Start, End, Style, Text\nDialogue: 0,0:00:01.00,0:00:02.00,Default,\n",
        ));

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());
        $this->assertCount(1, $file->getLines());
        $this->assertSame('', $file->getLines()[0]->getText());
    }

    // Field mapping and whitespace

    /**
     * The fields are read by NAME, so a format that orders them unusually still lands the
     * right values, and `$matches[1]`/`$matches[2]` are the key and the rest, in that
     * order.
     */
    public function testFieldsAreReadByNameNotByPosition(): void
    {
        $file = $this->createFile($this->assWithDialogue(
            "Format: Start, End, Layer, Style, Text\n"
            . "Dialogue: 0:00:11.50,0:00:12.25,0,Default,Reordered\n",
        ));

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());

        $line = $file->getLines()[0];
        $this->assertSame(11.5, $line->getStartTime());
        $this->assertSame(12.25, $line->getEndTime());
        $this->assertSame('Reordered', $line->getText());
    }

    /**
     * The original times are stored TRIMMED. They are written straight back into an ASS
     * `Dialogue:` line, where a stray space shifts the field.
     */
    public function testTheOriginalTimesAreStoredTrimmed(): void
    {
        $file = $this->createFile($this->assWithDialogue(
            "Format: Layer, Start, End, Text\nDialogue: 0, 0:00:01.00 , 0:00:02.00 ,Hello\n",
        ));

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());

        $line = $file->getLines()[0];
        $this->assertSame('0:00:01.00', $line->getOriginalStartTime());
        $this->assertSame('0:00:02.00', $line->getOriginalEndTime());
    }

    /** Both indices are set, and they agree. The running count starting at 1. */
    public function testIndexAndOriginalIndexAgree(): void
    {
        $file = $this->createFile($this->assWithDialogue(
            "Format: Layer, Start, End, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,One\n"
            . "Dialogue: 0,0:00:03.00,0:00:04.00,Two\n",
        ));

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());

        $lines = $file->getLines();
        $this->assertSame([1, 2], array_map(static fn(SubtitleLine $l): int => $l->getIndex(), $lines));
        $this->assertSame([1, 2], array_map(static fn(SubtitleLine $l): int => $l->getOriginalIndex(), $lines));
    }

    /**
     * A section header must own its whole line. Dropping either anchor from
     * `/^\[(.+)\]$/` makes a dialogue line whose text happens to contain `[…]` read as a
     * new section, which ends the events and sends the rest of the file to the footer.
     */
    public function testBracketsInsideDialogueTextDoNotStartASection(): void
    {
        $file = $this->createFile($this->assWithDialogue(
            "Format: Layer, Start, End, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,he said [loudly] and left\n"
            . "Dialogue: 0,0:00:03.00,0:00:04.00,then this\n",
        ));

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());

        $this->assertCount(2, $file->getLines());
        $this->assertSame('he said [loudly] and left', $file->getLines()[0]->getText());
        $this->assertSame("\n", $file->getFooter());
    }

    /**
     * `Comment:` lines are events too, and are parsed the same way. The key regex takes
     * any word before the colon, and its `$` anchor makes the rest of the line the data.
     */
    public function testACommentEventIsParsedLikeADialogue(): void
    {
        $file = $this->createFile($this->assWithDialogue(
            "Format: Layer, Start, End, Text\n"
            . "Comment: 0,0:00:01.00,0:00:02.00,a note\n",
        ));

        $this->assertTrue($this->rule->parseFile($file)->isSuccess());

        $this->assertCount(1, $file->getLines());
        $this->assertSame('a note', $file->getLines()[0]->getText());
        $this->assertSame('Comment: 0,0:00:01.00,0:00:02.00,a note', $file->getLines()[0]->getFullLine());
    }
}
