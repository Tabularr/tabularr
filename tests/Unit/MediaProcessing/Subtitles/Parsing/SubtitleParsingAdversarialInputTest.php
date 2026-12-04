<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Parsing;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AdversarialCorpus;

/**
 * What the subtitle parsing pipeline does with subtitle files as they actually arrive.
 *
 * Every `.srt` and `.ass` this app opens was written by somebody else. A subtitle site, a
 * scene release, OCR software, a hand edit. They are routinely Windows-1252, sometimes
 * UTF-16, occasionally an ASS file wearing a `.srt` extension, and now and then simply
 * cut off mid-cue. The pipeline's contract on all of it:
 *
 *  1. A file that cannot be read as cues is a typed failure rather than a success with zero
 *     cues. This is the one with teeth. Zero cues and a clean parse are the same value to the
 *     caller, and the writing side installs the result over the original, so a zero that says
 *     nothing is how a subtitle gets emptied. PCRE returns `false` on a backtrack blow-out,
 *     which a multi-megabyte cue produces, and that used to land in exactly that hole.
 *  2. A cue that survives keeps its text. Four of the SRT text corrections carry `/u`,
 *     and PCRE refuses a `/u` pattern outright on a subject that is not valid UTF-8.
 *     Coalescing that refusal to `''` emptied the cue. A parse that reported success and
 *     deleted the dialogue it was asked to read.
 *  3. No uncaught throwable. A mangled ASS `Format:` line used to reach a `string`
 *     parameter with null and take the whole job down with a `TypeError`.
 *  4. Cue text is inert. Quotes, backticks, `%`, `!`, `$(id)` and SQL fragments in a
 *     cue are dialogue. They pass through byte-for-byte; escaping is the business of
 *     whoever later builds an argv or a statement.
 *
 * The corpus is in `tests/Fixtures/AdversarialParserInput/subtitles/`. The byte-exact
 * cases, CP1252, UTF-16LE with and without a BOM, a file mixing two encodings, are
 * files because they could not survive being retyped. The absurd-size cases are generated
 * here rather than committed.
 */
final class SubtitleParsingAdversarialInputTest extends TestCase
{
    private const string HOSTILE = 'A"B`C%D!E $(id) `id` ; rm -rf / \'); DROP TABLE media_files; --';

    private StringUtils $stringUtils;

    protected function setUp(): void
    {
        $this->stringUtils = new StringUtils(self::createStub(LoggerInterface::class));
    }

    private function srtRule(): SrtParsingRule
    {
        return new SrtParsingRule(
            self::createStub(LoggerInterface::class),
            new SubtitleLineFactory(),
            $this->stringUtils,
        );
    }

    private function assRule(): AssParsingRule
    {
        return new AssParsingRule(new SubtitleLineFactory(), $this->stringUtils);
    }

    private function router(): SubtitleParser
    {
        $srt = $this->srtRule();

        return new SubtitleParser(
            self::createStub(ResultHandler::class),
            new SubtitleFileReader(
                self::createStub(LoggerInterface::class),
                new SubtitleTextNormalizer(self::createStub(LoggerInterface::class)),
            ),
            $srt,
            $this->assRule(),
            new VttParsingRule($srt, self::createStub(ResultHandler::class)),
        );
    }

    /** A SubtitleFile whose contents are set directly, bypassing the reader. */
    private function inMemory(string $extension, string $contents): SubtitleFile
    {
        $file = new SubtitleFile('C:/nonexistent/probe.' . $extension, new SubtitleCleanerFileData());
        $file->setContents($contents);

        return $file;
    }

    /** A SubtitleFile pointing at a real corpus file, for the reader to open. */
    private function onDisk(string $relative): SubtitleFile
    {
        return new SubtitleFile(AdversarialCorpus::path('subtitles/' . $relative), new SubtitleCleanerFileData());
    }

    // The whole corpus, through the real front door

    /** @return iterable<string, array{string}> */
    public static function subtitleCorpus(): iterable
    {
        foreach (AdversarialCorpus::files('subtitles') as $name => $_path) {
            yield $name => [$name];
        }
    }

    public function testTheSubtitleCorpusDirectoryActuallyHoldsFixtures(): void
    {
        // A data provider over an empty directory reports zero cases and leaves the suite
        // green while testing nothing, so the emptiness is asserted out loud.
        self::assertNotSame([], AdversarialCorpus::files('subtitles'));
    }

    #[DataProvider('subtitleCorpus')]
    public function testEveryCorpusFileEitherParsesOrFailsButNeverThrows(string $name): void
    {
        // The router owns extension routing, the encoding normalization and the per-format
        // rule, so this is the path a real caller takes. Whatever the verdict, it has to be
        // a Result. An uncaught throwable here kills the job that was fixing subtitles.
        $result = $this->router()->parseFile($this->onDisk($name));

        self::assertTrue($result->isSuccess() || $result->isFailure());
    }

    // (a) Truncated

    public function testATruncatedSrtParsesToNoCuesWithoutInventingOne(): void
    {
        $file = $this->onDisk('truncated.srt');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $file->getLines());
    }

    public function testATruncatedAssEventIsRefusedWithATypedFailure(): void
    {
        $file = $this->onDisk('truncated.ass');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isSubtype(ResultSubtype::ParsingFailure));
    }

    // (b) Empty, and the mislabeled-format shape

    public function testAnEmptySubtitleFileParsesToNoCues(): void
    {
        $file = $this->onDisk('empty.srt');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $file->getLines());
    }

    public function testAnAssFileWearingASrtExtensionYieldsNoCuesRatherThanGarbage(): void
    {
        // Common enough to be worth pinning: it is not SubRip, so SubRip finds nothing in
        // it, and must not half-read its `[Script Info]` header as a cue.
        $file = $this->onDisk('not-subrip.srt');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $file->getLines());
    }

    public function testAnUnsupportedExtensionIsRefusedByExtensionNotByGuessing(): void
    {
        $file = $this->inMemory('sub', "1\n00:00:01,000 --> 00:00:02,000\nHello\n");

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSubtype(ResultSubtype::InvalidFileExtensionFailure));
    }

    // (c) Wrong-shaped fields

    public function testAnAssFormatLineWithoutStartOrEndIsRefusedInsteadOfCrashing(): void
    {
        // This was an uncaught TypeError: `Start` is read by name out of a map built only
        // from the fields BEFORE `Text`, so a Format line without it handed null to a
        // `string` parameter.
        $file = $this->onDisk('events-without-start.ass');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Start', $result->getMessage());
    }

    public function testAnAssFormatLineMissingOnlyEndIsRefusedToo(): void
    {
        // Both fields are read by name; missing either one is the same crash, so both are
        // asserted rather than trusting one check to stand for the pair.
        $file = $this->inMemory('ass', "[Events]\nFormat: Layer, Start, Text\nDialogue: 0,0:00:01.00,Hi\n");

        $result = $this->assRule()->parseFile($file);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('End', $result->getMessage());
    }

    public function testAnAssFormatLineListingStartAfterTextIsRefusedToo(): void
    {
        // Present in the Format line but never in the map: the same crash by another route.
        $file = $this->onDisk('events-text-before-start.ass');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Start', $result->getMessage());
    }

    public function testAssEventsWithUnreadableTimesParseToZeroRatherThanAWarningAndAGuess(): void
    {
        $file = $this->onDisk('unreadable-times.ass');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertCount(2, $file->getLines());
        foreach ($file->getLines() as $line) {
            self::assertSame(0.0, $line->getStartTime());
            self::assertSame(0.0, $line->getEndTime());
        }
        // The text is still there. A time nobody can read is not a reason to lose it.
        self::assertSame('Empty times', $file->getLines()[0]->getText());
    }

    public function testAnAbsurdCueIndexIsNotStoredAsTheCuesIndex(): void
    {
        // `\d+` matches a thirty-digit run and `(int)` on it saturates to PHP_INT_MAX. An
        // index that points at nothing. The parser's own running count is the fallback.
        $file = $this->inMemory('srt', str_repeat('9', 30) . "\n00:00:01,000 --> 00:00:02,000\nHi\n");

        $result = $this->srtRule()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $file->getLines()[0]->getIndex());
    }

    public function testAPlausibleCueIndexIsStillHonored(): void
    {
        $file = $this->inMemory('srt', "7\n00:00:01,000 --> 00:00:02,000\nHi\n");

        self::assertTrue($this->srtRule()->parseFile($file)->isSuccess());

        self::assertSame(7, $file->getLines()[0]->getIndex());
    }

    public function testACueIndexAtTheDigitBoundIsStillHonored(): void
    {
        // The exact boundary. Nine digits is far past any real cue count; the bound exists
        // only to stop `(int)` saturating, so this keeps it from creeping down onto one.
        $file = $this->inMemory('srt', "999999999\n00:00:01,000 --> 00:00:02,000\nHi\n");

        self::assertTrue($this->srtRule()->parseFile($file)->isSuccess());

        self::assertSame(999999999, $file->getLines()[0]->getIndex());
    }

    public function testACueNumberedZeroFallsBackToThePositionalIndex(): void
    {
        // SRT indexes are 1-based, so `0` is a file saying nothing useful about this cue's
        // position. The parser's own running count is the answer, not a stored 0.
        $file = $this->inMemory('srt', "0\n00:00:01,000 --> 00:00:02,000\nHi\n");

        self::assertTrue($this->srtRule()->parseFile($file)->isSuccess());

        self::assertSame(1, $file->getLines()[0]->getIndex());
    }

    public function testAFourDigitCueIndexIsStillHonored(): void
    {
        // A feature-length subtitle runs past a thousand cues, so the "implausible" test
        // has to be about saturation, not about length. This is the counter-test that
        // keeps the digit bound from being tightened into rejecting real files.
        $file = $this->inMemory('srt', "1234\n00:00:01,000 --> 00:00:02,000\nHi\n");

        self::assertTrue($this->srtRule()->parseFile($file)->isSuccess());

        self::assertSame(1234, $file->getLines()[0]->getIndex());
    }

    // (d) Absurd sizes

    public function testATenMegabyteSingleCueIsAParsingFailureNotAnEmptySuccess(): void
    {
        // PCRE gives up on this (backtrack limit) and returns false, leaving the match
        // array empty. Reported as success, that is a zero-cue "parse" of a file that
        // plainly has one, and the writer would install it over the original.
        $file = $this->inMemory(
            'srt',
            "1\n00:00:01,000 --> 00:00:02,000\n" . str_repeat('a', 10 * 1024 * 1024) . "\n",
        );

        $result = $this->srtRule()->parseFile($file);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isSubtype(ResultSubtype::ParsingFailure));
        self::assertSame([], $file->getLines());
    }

    public function testTwentyThousandOrdinaryCuesStillParse(): void
    {
        // The counter-test: the failure above must be about PCRE giving up, not about size.
        $body = '';
        for ($i = 1; $i <= 20_000; $i++) {
            $body .= $i . "\n00:00:0" . ($i % 10) . ',000 --> 00:00:0'
                . (($i + 1) % 10) . ",000\nLine " . $i . "\n\n";
        }
        $file = $this->inMemory('srt', $body);

        $result = $this->srtRule()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertCount(20_000, $file->getLines());
    }

    public function testATenMegabyteAssDialogueIsReadWhole(): void
    {
        $text = str_repeat('a', 10 * 1024 * 1024);
        $file = $this->inMemory(
            'ass',
            "[Events]\nFormat: Layer, Start, End, Text\nDialogue: 0,0:00:01.00,0:00:02.00," . $text . "\n",
        );

        $result = $this->assRule()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $file->getLines());
        self::assertSame(strlen($text), strlen($file->getLines()[0]->getText()));
    }

    // (e) Invalid UTF-8 and mixed encodings

    public function testAWindows1252SubtitleKeepsItsAccentedText(): void
    {
        $file = $this->onDisk('cp1252.srt');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertCount(2, $file->getLines());
        self::assertSame('Café naïve', $file->getLines()[0]->getText());
    }

    public function testAFileMixingUtf8AndWindows1252CuesKeepsBoth(): void
    {
        $file = $this->onDisk('mixed-encoding.srt');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertCount(2, $file->getLines());
        self::assertSame('Café in UTF-8', $file->getLines()[0]->getText());
        self::assertSame('Café in CP1252', $file->getLines()[1]->getText());
    }

    public function testAUtf16SubtitleWithABomIsReadAsCues(): void
    {
        $file = $this->onDisk('utf16le-bom.srt');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $file->getLines());
        self::assertSame('Hello', $file->getLines()[0]->getText());
    }

    public function testAUtf16SubtitleWithoutABomIsReadAsCues(): void
    {
        $file = $this->onDisk('utf16le-no-bom.srt');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $file->getLines());
        self::assertSame('Hello', $file->getLines()[0]->getText());
    }

    public function testAWindows1252CueReachingTheSrtRuleDirectlyIsNotEmptied(): void
    {
        // Bypassing the reader on purpose: this is the shape that used to wipe the cue,
        // because a /u correction pattern refuses an invalid-UTF-8 subject and the null
        // was coalesced to ''. The rule must not depend on the normalizer for that.
        $file = $this->inMemory('srt', "1\n00:00:01,000 --> 00:00:02,000\nCaf\xE9 na\xEFve\n");

        $result = $this->srtRule()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $file->getLines());
        self::assertSame("Caf\xE9 na\xEFve", $file->getLines()[0]->getText());
    }

    public function testAWindows1252AssDialogueIsNotEmptiedEither(): void
    {
        $file = $this->onDisk('cp1252.ass');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertSame('Café naïve', $file->getLines()[0]->getText());
    }

    // (f) Hostile content

    public function testHostileCueTextArrivesInertAndUnchanged(): void
    {
        $file = $this->onDisk('hostile-metadata.srt');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $file->getLines());
        $text = $file->getLines()[0]->getText();
        foreach (['"', '%', '!', '$(id)', 'rm -rf /', 'DROP TABLE media_files'] as $needle) {
            self::assertStringContainsString($needle, $text);
        }
    }

    public function testHostileAssDialogueArrivesInertAndUnchanged(): void
    {
        $file = $this->onDisk('hostile-metadata.ass');

        $result = $this->router()->parseFile($file);

        self::assertTrue($result->isSuccess());
        $text = $file->getLines()[0]->getText();
        self::assertStringContainsString('$(id)', $text);
        self::assertStringContainsString('DROP TABLE media_files', $text);
    }

    public function testAHostileCueSurvivesTheSrtRuleWithoutBeingEscaped(): void
    {
        $file = $this->inMemory('srt', "1\n00:00:01,000 --> 00:00:02,000\n" . self::HOSTILE . "\n");

        self::assertTrue($this->srtRule()->parseFile($file)->isSuccess());

        // No added backslashes, no quoting: escaping belongs to whoever builds the argv.
        self::assertStringNotContainsString('\\"', $file->getLines()[0]->getText());
        self::assertStringContainsString('"', $file->getLines()[0]->getText());
    }

    // The time helper both rules lean on

    /** @return iterable<string, array{string, float}> */
    public static function unreadableTimes(): iterable
    {
        yield 'empty' => ['', 0.0];
        yield 'a word' => ['notatime', 0.0];
        yield 'no colon at all' => ['12345', 0.0];
        yield 'four parts' => ['1:2:3:4', 0.0];
        yield 'valid hms' => ['00:01:30,500', 90.5];
        yield 'valid ms' => ['01:30,500', 90.5];
    }

    #[DataProvider('unreadableTimes')]
    public function testAnUnreadableSubtitleTimeReadsAsZeroRatherThanWarningAndGuessing(
        string $time,
        float $expected,
    ): void {
        // A colon-less time used to destructure `explode(':', …)` blind: "Undefined array
        // key 1", then the missing part read as 0. ASS files produce this routinely.
        self::assertSame($expected, $this->stringUtils->convertSubtitleTimeToSeconds($time));
    }
}
