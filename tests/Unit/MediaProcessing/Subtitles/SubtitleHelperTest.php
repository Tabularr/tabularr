<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleHelperTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var RunOptions&Stub */
    private RunOptions $runOptions;

    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    /** @var StringUtils&Stub */
    private StringUtils $stringUtils;

    private SubtitleHelper $helper;

    protected function setUp(): void
    {
        $this->runOptions = self::createStub(RunOptions::class);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->stringUtils = self::createStub(StringUtils::class);
        $this->helper = new SubtitleHelper($this->runOptions, $this->logger, $this->stringUtils);
    }

    // parseAssSubtitle

    /** A file containing zero reaches the parser as readable content. */
    public function testParseAssSubtitleReadsZeroContent(): void
    {
        $path = $this->createTempFile('0');
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $result = $this->helper->parseAssSubtitle($path);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame('parsing_failure', $result->getSubtype()?->value);
        self::assertSame('Failed to parse ASS file.', $result->getMessage());
    }

    /** A zero line in Events reports a parsing failure rather than disappearing. */
    public function testParseAssSubtitleKeepsZeroLine(): void
    {
        $path = $this->createTempFile("[Events]\n0\n");
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $result = $this->helper->parseAssSubtitle($path);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame('parsing_failure', $result->getSubtype()?->value);
        self::assertStringContainsString('0', $result->getMessage());
    }

    public function testParseAssSubtitleParsesDialogueLines(): void
    {
        $ass = $this->minimalAss("Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello world\n");
        $path = $this->createTempFile($ass);

        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $result = $this->helper->parseAssSubtitle($path);

        $this->assertTrue($result->isSuccess());
        /** @var array<string, array<string, array<int, array<string, int|string>>>> $data */
        $data = $result->getValue();
        $this->assertArrayHasKey('Events', $data);
        $this->assertArrayHasKey('Dialogue', $data['Events']);
        $this->assertSame('Hello world', $data['Events']['Dialogue'][0]['Text']);
    }

    public function testParseAssSubtitleParsesMultipleSections(): void
    {
        $ass = "[Script Info]\nTitle: Test Movie\n\n"
            . "[V4+ Styles]\nFormat: Name, Fontname\nStyle: Default,Arial\n\n"
            . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n";
        $path = $this->createTempFile($ass);

        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $result = $this->helper->parseAssSubtitle($path);

        $this->assertTrue($result->isSuccess());
        /** @var array<string, array<string, array<int, array<string, int|string>>>> $data */
        $data = $result->getValue();
        $this->assertArrayHasKey('Script Info', $data);
        $this->assertArrayHasKey('V4+ Styles', $data);
        $this->assertArrayHasKey('Events', $data);
    }

    public function testParseAssSubtitleReturnsFailureForNonexistentFile(): void
    {
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $result = $this->helper->parseAssSubtitle('/nonexistent/test.ass');

        $this->assertTrue($result->isFailure());
    }

    public function testParseAssSubtitleHandlesEmptyFile(): void
    {
        $path = $this->createTempFile('');

        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $result = $this->helper->parseAssSubtitle($path);

        $this->assertTrue($result->isFailure());
    }

    public function testParseAssSubtitleHandlesNumericValuesInDialogue(): void
    {
        $ass = $this->minimalAss("Dialogue: 5,0:00:01.00,0:00:02.00,Default,,10,20,30,,Hello\n");
        $path = $this->createTempFile($ass);

        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $result = $this->helper->parseAssSubtitle($path);

        $this->assertTrue($result->isSuccess());
        /** @var array<string, array<string, array<int, array<string, int|string>>>> $data */
        $data = $result->getValue();
        $dialogue = $data['Events']['Dialogue'][0];
        $this->assertSame(5, $dialogue['Layer']);
        $this->assertSame(10, $dialogue['MarginL']);
        $this->assertSame(20, $dialogue['MarginR']);
        $this->assertSame(30, $dialogue['MarginV']);
    }

    // addTempFile / writePlaceholderIfEmpty

    public function testAddTempFileAccumulatesSoEveryTrackedPathIsDeleted(): void
    {
        // addTempFile appends. A second call must not replace the first. Without
        // the accumulation, only the last-added temp would ever be cleaned up.
        $this->runOptions->method('isRemoveTempTracks')->willReturn(true);

        $first = $this->createTempFile('first');
        $second = $this->createTempFile('second');
        $this->helper->addTempFile($first);
        $this->helper->addTempFile($second);

        $this->helper->deleteTempFiles(self::createStub(TaskRunFile::class), null);

        $this->assertFileDoesNotExist($first);
        $this->assertFileDoesNotExist($second);
    }

    public function testAddTempFileToleratesAPathThatNoLongerExists(): void
    {
        // A temp a processor already moved/removed must not make cleanup fail:
        // deleteTempFiles guards each unlink with file_exists().
        $this->runOptions->method('isRemoveTempTracks')->willReturn(true);

        $gone = $this->createTempFile('gone');
        unlink($gone);
        $this->helper->addTempFile($gone);

        $survivor = $this->createTempFile('survivor');
        $this->helper->addTempFile($survivor);

        $this->helper->deleteTempFiles(self::createStub(TaskRunFile::class), null);

        // The missing entry did not abort the loop. The later entry still went.
        $this->assertFileDoesNotExist($survivor);
    }

    // deleteTempFiles

    public function testDeleteTempFilesRemovesOnlyTrackedFiles(): void
    {
        // Regression guard: cleanup must delete exactly what was tracked via
        // addTempFile. Never blind-delete a co-located temp another process owns.
        $this->runOptions->method('isRemoveTempTracks')->willReturn(true);

        $tracked = $this->createTempFile('tracked');
        $untracked = $this->createTempFile('untracked');
        $this->helper->addTempFile($tracked);

        $this->helper->deleteTempFiles(self::createStub(TaskRunFile::class), null);

        $this->assertFileDoesNotExist($tracked);
        $this->assertFileExists($untracked);
    }

    public function testDeleteTempFilesKeepsFilesWhenCleanupDisabled(): void
    {
        $this->runOptions->method('isRemoveTempTracks')->willReturn(false);

        $tracked = $this->createTempFile('tracked');
        $this->helper->addTempFile($tracked);

        $this->helper->deleteTempFiles(self::createStub(TaskRunFile::class), null);

        $this->assertFileExists($tracked);
    }

    public function testDeleteTempFilesClearsTrackingSoASecondCallIsANoOp(): void
    {
        // After a cleanup, a fresh temp with the same path must NOT be deleted by a
        // later cleanup that tracked nothing. The tracked list is reset each call.
        $this->runOptions->method('isRemoveTempTracks')->willReturn(true);

        $tracked = $this->createTempFile('tracked');
        $this->helper->addTempFile($tracked);
        $this->helper->deleteTempFiles(self::createStub(TaskRunFile::class), null);
        $this->assertFileDoesNotExist($tracked);

        // Re-create a file at the very same path. (Written directly rather than
        // rename()d into place: rename() into the system temp dir is denied on
        // Windows, which silently left this file absent and made the assertion
        // below fail for a reason that had nothing to do with the contract.)
        file_put_contents($tracked, 'recreated');
        self::assertFileExists($tracked, 'precondition: the path was re-created');

        // Nothing tracked this time. The recreated file survives.
        $this->helper->deleteTempFiles(self::createStub(TaskRunFile::class), null);
        $this->assertFileExists($tracked);
    }

    public function testEmptySrtHandlerFillsEmptyFile(): void
    {
        $path = $this->createTemporaryFile('test_srt', 'test_srt.tmp');
        // File is empty

        self::assertTrue($this->helper->writePlaceholderIfEmpty($path)->isSuccess());

        /** @var string $contents */
        $contents = file_get_contents($path);
        $this->assertNotEmpty($contents);
        $this->assertStringContainsString('00:00:00,000', $contents);
    }

    /** A track that is gone is a failure, and no file of blank cues appears in its place. */
    public function testAnSrtThatIsGoneGetsNoPlaceholder(): void
    {
        $path = $this->createTemporaryDirectory('gone') . '/track.srt';

        $result = $this->helper->writePlaceholderIfEmpty($path);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith("The subtitle could not be read\n" . PathNormalizer::forDisplay($path) . ': ', $result->getMessage());
        self::assertFileDoesNotExist($path);
    }

    /** An empty track that refuses the write is a failure, and stays empty. */
    public function testAnEmptySrtThatCannotBeWrittenIsAFailure(): void
    {
        $path = $this->createTempFile('');
        chmod($path, 0444);
        if (is_writable($path)) {
            self::markTestSkipped('This account writes a read-only file.');
        }

        $result = $this->helper->writePlaceholderIfEmpty($path);
        $holds = file_get_contents($path);
        chmod($path, 0666);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith("The subtitle could not be written\n" . PathNormalizer::forDisplay($path) . ': ', $result->getMessage());
        self::assertSame('', $holds);
    }

    /** A temp file that cannot be deleted is logged with the reason, and the others still go. */
    public function testATempFileThatCannotBeDeletedStopsNothing(): void
    {
        $folder = $this->createTemporaryDirectory('undeletable');
        // unlink() refuses a folder on every platform, as it refuses a file another program holds.
        $stuck = $folder . '/stuck.srt';
        mkdir($stuck);
        $idx = $folder . '/stuck.idx';
        mkdir($idx);
        mkdir($folder . '/stuck.sub');
        $after = $folder . '/after.srt';
        file_put_contents($after, 'text');
        $warnings = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string|array $message) use (&$warnings): void {
            $warnings[] = is_string($message) ? $message : '';
        });
        $this->runOptions->method('isRemoveTempTracks')->willReturn(true);
        $helper = new SubtitleHelper($this->runOptions, $logger, $this->stringUtils);
        $helper->addTempFile($stuck);
        $helper->addTempFile($after);

        $helper->deleteTempFiles(self::createStub(TaskRunFile::class), [$this->trackAt($idx)]);

        self::assertFileDoesNotExist($after);
        self::assertCount(3, $warnings);
        foreach ([$idx, $folder . '/stuck.sub', $stuck] as $index => $path) {
            self::assertStringStartsWith('A temporary file could not be deleted: ' . PathNormalizer::forDisplay($path) . ': ', $warnings[$index]);
        }
    }

    public function testEmptySrtHandlerLeavesNonEmptyFile(): void
    {
        $path = $this->createTempFile("1\n00:00:01,000 --> 00:00:02,000\nHello\n");

        self::assertTrue($this->helper->writePlaceholderIfEmpty($path)->isSuccess());

        /** @var string $contents */
        $contents = file_get_contents($path);
        $this->assertStringContainsString('Hello', $contents);
    }

    // parseAssSubtitle: the whole parsed document

    /**
     * The parse result, asserted whole rather than by probing one key.
     *
     * This array is the input to `AssSubtitleAnalyzer::canConvertAss()`, which decides
     * whether a subtitle is convertible at all. So what matters is the exact shape:
     * section names as keys, `Script Info` as key/value pairs with numeric strings turned
     * into floats, styles keyed by their `Name` with the remaining `Format:` fields mapped
     * onto them, and events collected under `Dialogue`.
     */
    public function testParseAssSubtitleReturnsTheWholeDocumentShape(): void
    {
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $path = $this->createTempFile(
            "[Script Info]\n"
            . "; a note\n"
            . "; another note\n"
            . "Title: Some Film\n"
            . "PlayResX: 1920\n"
            . "\n"
            . "[V4+ Styles]\n"
            . "Format: Name, Fontname, Fontsize, Bold\n"
            . "Style: Default,Arial,20,0\n"
            . "Style: Signs,Verdana,18,-1\n"
            . "\n"
            . "[Events]\n"
            . "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello, world\n"
            . "Comment: 1,0:00:03.00,0:00:04.00,Signs,Bob,10,20,30,fx,A sign\n",
        );

        $result = $this->helper->parseAssSubtitle($path);
        $this->assertTrue($result->isSuccess());

        $this->assertSame([
            'Script Info' => [
                'Notes'    => ['; a note', '; another note'],
                'Title'    => 'Some Film',
                'PlayResX' => 1920.0,
            ],
            'V4+ Styles'  => [
                'Default' => ['Fontname' => 'Arial', 'Fontsize' => 20.0, 'Bold' => 0.0],
                'Signs'   => ['Fontname' => 'Verdana', 'Fontsize' => 18.0, 'Bold' => -1.0],
            ],
            'Events'      => [
                'Dialogue' => [
                    [
                        'Layer'   => 0,
                        'Start'   => '0:00:01.00',
                        'End'     => '0:00:02.00',
                        'Style'   => 'Default',
                        'Name'    => '',
                        'MarginL' => 0,
                        'MarginR' => 0,
                        'MarginV' => 0,
                        'Effect'  => '',
                        'Text'    => 'Hello, world',
                    ],
                    [
                        'Layer'   => 1,
                        'Start'   => '0:00:03.00',
                        'End'     => '0:00:04.00',
                        'Style'   => 'Signs',
                        'Name'    => 'Bob',
                        'MarginL' => 10,
                        'MarginR' => 20,
                        'MarginV' => 30,
                        'Effect'  => 'fx',
                        'Text'    => 'A sign',
                    ],
                ],
            ],
        ], $result->getValue());
    }

    /**
     * The `Format:` and `Style:` prefixes are skipped by an exact width, 8 and 7, and one
     * character either way leaves a colon on the first field name or eats a letter of the
     * style's own name.
     */
    public function testTheStyleFormatPrefixesAreSkippedExactly(): void
    {
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $path = $this->createTempFile(
            "[V4+ Styles]\nFormat: Name, Fontname\nStyle: Default,Arial\n",
        );

        $result = $this->helper->parseAssSubtitle($path);
        $this->assertTrue($result->isSuccess());

        $this->assertSame(['V4+ Styles' => ['Default' => ['Fontname' => 'Arial']]], $result->getValue());
    }

    /**
     * `Dialogue: ` is ten characters and the split is limited to the field count, so the
     * Text field keeps every comma in it. The limit is what makes a subtitle containing
     * commas survive at all.
     */
    public function testTheDialoguePrefixIsSkippedExactlyAndTextKeepsItsCommas(): void
    {
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $path = $this->createTempFile($this->minimalAss(
            "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,one, two, three\n",
        ));

        $result = $this->helper->parseAssSubtitle($path);
        $this->assertTrue($result->isSuccess());

        /** @var array<int, array<string, mixed>> $dialogues */
        $dialogues = $this->parsed($result)['Events']['Dialogue'];
        $dialogue = $dialogues[0];
        $this->assertSame(0, $dialogue['Layer']);
        $this->assertSame('0:00:01.00', $dialogue['Start']);
        $this->assertSame('one, two, three', $dialogue['Text']);
    }

    /**
     * A section header must own its whole line. An event whose Text contains `[…]` is not
     * a new section, and a `[` mid-line does not open one either.
     */
    public function testBracketsInsideALineDoNotOpenASection(): void
    {
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $path = $this->createTempFile($this->minimalAss(
            "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,he said [loudly]\n",
        ));

        $result = $this->helper->parseAssSubtitle($path);
        $this->assertTrue($result->isSuccess());

        $this->assertSame(['Script Info', 'V4+ Styles', 'Events'], array_keys($this->parsed($result)));
        /** @var array<int, array<string, mixed>> $dialogues */
        $dialogues = $this->parsed($result)['Events']['Dialogue'];
        $this->assertSame('he said [loudly]', $dialogues[0]['Text']);
    }

    /** A line in `[Events]` that is neither a format, a comment nor an event is refused. */
    public function testAnUnrecognizedEventsLineIsRefused(): void
    {
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $path = $this->createTempFile($this->minimalAss("Nonsense here\n"));

        $result = $this->helper->parseAssSubtitle($path);

        $this->assertTrue($result->isParsingFailure());
        $this->assertStringContainsString('Nonsense here', $result->getMessage());
    }

    /** The same for `[V4+ Styles]`. */
    public function testAnUnrecognizedStylesLineIsRefused(): void
    {
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $path = $this->createTempFile("[V4+ Styles]\nFormat: Name, Fontname\nNonsense\n");

        $result = $this->helper->parseAssSubtitle($path);

        $this->assertTrue($result->isParsingFailure());
        $this->assertStringContainsString('Nonsense', $result->getMessage());
    }

    /** The v4 spelling of the styles section is read the same way as v4+. */
    public function testTheV4StylesSectionIsReadToo(): void
    {
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $path = $this->createTempFile("[V4 Styles]\nFormat: Name, Fontname\nStyle: Default,Arial\n");

        $result = $this->helper->parseAssSubtitle($path);
        $this->assertTrue($result->isSuccess());

        $this->assertSame(['V4 Styles' => ['Default' => ['Fontname' => 'Arial']]], $result->getValue());
    }

    /**
     * A comment line inside `[Events]` is skipped and the events after it still parse.
     * `continue`, not `break`, and not the "can't figure out" refusal either.
     */
    public function testACommentInsideEventsIsSkipped(): void
    {
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $path = $this->createTempFile($this->minimalAss(
            "; a commented-out cue\n"
            . "Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Kept\n",
        ));

        $result = $this->helper->parseAssSubtitle($path);
        $this->assertTrue($result->isSuccess());

        /** @var array<int, array<string, mixed>> $dialogues */
        $dialogues = $this->parsed($result)['Events']['Dialogue'];
        $this->assertCount(1, $dialogues);
        $this->assertSame('Kept', $dialogues[0]['Text']);
    }

    /**
     * CRLF and lone-CR line endings are both normalized before the file is split. A
     * Windows-authored ASS otherwise leaves a `\r` on every value, and `[Events]\r` never
     * matches the section regex at all.
     */
    public function testCarriageReturnsAreNormalizedBeforeSplitting(): void
    {
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $body = $this->minimalAss("Dialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Windows\n");

        $crlf = $this->helper->parseAssSubtitle($this->createTempFile(str_replace("\n", "\r\n", $body)));
        $this->assertTrue($crlf->isSuccess());
        /** @var array<int, array<string, mixed>> $crlfDialogues */
        $crlfDialogues = $this->parsed($crlf)['Events']['Dialogue'];
        $this->assertSame('Windows', $crlfDialogues[0]['Text']);

        $cr = $this->helper->parseAssSubtitle($this->createTempFile(str_replace("\n", "\r", $body)));
        $this->assertTrue($cr->isSuccess());
        /** @var array<int, array<string, mixed>> $crDialogues */
        $crDialogues = $this->parsed($cr)['Events']['Dialogue'];
        $this->assertSame('Windows', $crDialogues[0]['Text']);
    }

    /**
     * Only the four positional fields are read as integers; everything else stays the
     * string it was. A cue whose whole text is a number, a year, a count, must not come
     * back as an int, and `&&` mutated to `||` does exactly that to it.
     */
    public function testOnlyThePositionalFieldsAreCastToInt(): void
    {
        $this->stringUtils->method('removeBom')->willReturnArgument(0);

        $path = $this->createTempFile($this->minimalAss(
            "Dialogue: 7,0:00:01.00,0:00:02.00,Default,,1,2,3,,1997
",
        ));

        $result = $this->helper->parseAssSubtitle($path);
        $this->assertTrue($result->isSuccess());

        /** @var array<int, array<string, mixed>> $dialogues */
        $dialogues = $this->parsed($result)['Events']['Dialogue'];
        $dialogue = $dialogues[0];
        $this->assertSame(7, $dialogue['Layer']);
        $this->assertSame(1, $dialogue['MarginL']);
        $this->assertSame(2, $dialogue['MarginR']);
        $this->assertSame(3, $dialogue['MarginV']);
        $this->assertSame('1997', $dialogue['Text']);
        $this->assertSame('0:00:01.00', $dialogue['Start']);
    }

    /** The failure names the file it could not read. */
    public function testTheUnreadableFileFailureNamesThePath(): void
    {
        $missing = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wo24-no-such-file.ass';

        $result = $this->helper->parseAssSubtitle($missing);

        $this->assertTrue($result->isFileSystemFailure());
        $this->assertStringStartsWith('The subtitle could not be read' . "\n" . $missing . ': ', $result->getMessage());
    }

    // Helpers

    /**
     * The parsed document, named so the indexed reads below are typed.
     *
     * @param \App\Core\Models\Result<array<string, array<string, mixed>>> $result
     * @return array<string, array<string, mixed>>
     */
    private function parsed(\App\Core\Models\Result $result): array
    {
        self::assertTrue($result->isSuccess());

        /** @var array<string, array<string, mixed>> $value */
        $value = $result->getValue();

        return $value;
    }

    private function minimalAss(string $eventsSection): string
    {
        return "[Script Info]\n\n"
            . "[V4+ Styles]\nFormat: Name, Fontname\nStyle: Default,Arial\n\n"
            . "[Events]\n"
            . "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
            . $eventsSection;
    }

    private function createTempFile(string $content): string
    {
        $path = $this->createTemporaryFile('test_ass', 'test_ass.tmp');
        file_put_contents($path, $content);
        return $path;
    }

    private function trackAt(string $path): SubtitleTrack
    {
        $file = self::createStub(SubtitleFile::class);
        $file->method('getRealPath')->willReturn($path);
        $track = self::createStub(SubtitleTrack::class);
        $track->method('getSubtitleFile')->willReturn($file);

        return $track;
    }
}
