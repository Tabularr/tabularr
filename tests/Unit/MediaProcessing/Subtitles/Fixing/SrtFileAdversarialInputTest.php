<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipeline;
use App\MediaProcessing\Subtitles\Fixing\SubFixerPipelineFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AdversarialCorpus;
use Tests\Support\SubFixerPipelines;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * SubFixer's own cue reader, against subtitles as they actually arrive.
 *
 * {@see SrtFile::parseLines()} is a second, independent SubRip parser. SubFixer reads the
 * file itself rather than going through {@see \App\MediaProcessing\Subtitles\Parsing\SubtitleParser}
 *, and it is the one whose output gets written back over the original. Two things it had
 * to be taught, both of which produced a run that reported success having done nothing:
 *
 *  - Its cue pattern carries `/u`, and PCRE refuses a `/u` pattern outright on a subject
 *    that is not valid UTF-8. A Windows-1252 `.srt` read unconverted is zero cues, so the
 *    reader converts first through {@see SrtFile::toUtf8()}.
 *  - PCRE returning `false` is not "no cues". A multi-megabyte cue blows the backtrack
 *    limit; the empty match array that comes back is indistinguishable from an empty file.
 *
 * Neither can corrupt a subtitle, because CueLossGuard refuses to install an empty result.
 * Both are the silent half-parsed success this suite rules out, and without the first a
 * CP1252 subtitle is never fixed.
 */
final class SrtFileAdversarialInputTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SubFixerPipelineFactory $factory;
    private SubFixerPipeline $pipeline;

    protected function setUp(): void
    {
        // Every reshaping transform off, so what is asserted is the parse, not a plugin.
        $options = new SubFixerOptions([
            'modify-lines'         => 0,
            'split-long-lines'     => 0,
            'break-long-lines'     => 0,
            'merge-too-fast'       => 0,
            'merge-overlapping'    => 0,
            'move-sdh-up'          => 0,
            'move-lyrics-up'       => 0,
            'bring-uncrowded-down' => 0,
        ]);

        $this->factory = SubFixerPipelines::factory();
        $result = $this->factory->create($options);
        self::assertTrue($result->isSuccess(), 'pipeline failed to build');
        /** @var SubFixerPipeline $pipeline */
        $pipeline = $result->getValue();
        $this->pipeline = $pipeline;
    }

    private function tempFile(string $contents): string
    {
        $path = $this->createTemporaryDirectory('subfixer-adversarial') . '/subfixer-adversarial.srt';
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * Run one file through the real pipeline, returning it plus whatever the printer said.
     *
     * Always against a copy. The corpus files are tracked and byte-exact, and a changed one
     * would no longer hold the bytes it exists to hold.
     *
     * @return array{0: SrtFile, 1: string}
     */
    private function process(string $corpusPath): array
    {
        $contents = file_get_contents($corpusPath);
        self::assertIsString($contents, 'unreadable corpus file: ' . $corpusPath);
        $path = $this->tempFile($contents);

        $srtFile = $this->factory->createSrtFile($this->pipeline, $path);

        ob_start();
        try {
            $srtFile->process();
        } finally {
            $console = (string) ob_get_clean();
        }

        return [$srtFile, $console];
    }

    // The corpus itself

    /**
     * The legacy-encoding fixtures are only worth anything while they are still in a
     * legacy encoding. They are `-text` in `.gitattributes` so git cannot normalize them.
     * Converted to UTF-8, every assertion below still passes and proves nothing at all.
     *
     * @return iterable<string, array{string}>
     */
    public static function legacyEncodedFixtures(): iterable
    {
        yield 'cp1252 srt' => ['subtitles/cp1252.srt'];
        yield 'cp1252 ass' => ['subtitles/cp1252.ass'];
        yield 'mixed encoding srt' => ['subtitles/mixed-encoding.srt'];
    }

    #[DataProvider('legacyEncodedFixtures')]
    public function testTheLegacyEncodedFixturesAreStillNotValidUtf8(string $relative): void
    {
        $contents = file_get_contents(AdversarialCorpus::path($relative));

        self::assertIsString($contents);
        self::assertFalse(
            mb_check_encoding($contents, 'UTF-8'),
            $relative . ' has been converted to UTF-8 — it no longer tests what it exists to test.',
        );
    }

    // Legacy encodings

    public function testAWindows1252SubtitleIsReadAsCuesRatherThanAsNothing(): void
    {
        [$srtFile] = $this->process(AdversarialCorpus::path('subtitles/cp1252.srt'));

        self::assertCount(2, $srtFile->getLines());
        self::assertSame(2, $srtFile->fileStats->totalLines);
    }

    public function testAWindows1252SubtitlesAccentedTextSurvivesIntoTheOutput(): void
    {
        [$srtFile] = $this->process(AdversarialCorpus::path('subtitles/cp1252.srt'));

        self::assertStringContainsString('Café naïve', $srtFile->srtText);
    }

    public function testAFileMixingUtf8AndWindows1252CuesKeepsBoth(): void
    {
        [$srtFile] = $this->process(AdversarialCorpus::path('subtitles/mixed-encoding.srt'));

        self::assertCount(2, $srtFile->getLines());
        self::assertStringContainsString('Café in UTF-8', $srtFile->srtText);
        self::assertStringContainsString('Café in CP1252', $srtFile->srtText);
    }

    public function testAnAlreadyUtf8SubtitleIsNotRunThroughTheConversion(): void
    {
        // The counter-test for the conversion: it must fire only for a subject PCRE would
        // refuse, or every accented UTF-8 subtitle in the library gets mojibake.
        $path = $this->tempFile("1\n00:00:01,000 --> 00:00:02,000\nCafé naïve\n");

        [$srtFile, $console] = $this->process($path);

        self::assertStringContainsString('Café naïve', $srtFile->srtText);
        self::assertStringNotContainsString('not valid UTF-8', $console);
    }

    // PCRE giving up

    public function testATenMegabyteSingleCueIsReportedRatherThanReadAsAnEmptyFile(): void
    {
        $path = $this->tempFile(
            "1\n00:00:01,000 --> 00:00:02,000\n" . str_repeat('a', 10 * 1024 * 1024) . "\n",
        );

        [$srtFile, $console] = $this->process($path);

        self::assertSame([], $srtFile->getLines());
        self::assertStringContainsString('could not scan', $console);
        // Zero cues, so nothing is installed. CueLossGuard reads this number.
        self::assertSame(0, $srtFile->fileStats->newTotalLines);
    }

    // The shapes that legitimately hold no cues

    /** @return iterable<string, array{string}> */
    public static function cuelessFiles(): iterable
    {
        yield 'empty' => ['subtitles/empty.srt'];
        yield 'truncated' => ['subtitles/truncated.srt'];
        yield 'an ASS file with a .srt extension' => ['subtitles/not-subrip.srt'];
    }

    #[DataProvider('cuelessFiles')]
    public function testAFileWithNoCuesLeavesNothingToInstall(string $relative): void
    {
        [$srtFile, $console] = $this->process(AdversarialCorpus::path($relative));

        self::assertSame([], $srtFile->getLines());
        self::assertSame(0, $srtFile->fileStats->newTotalLines);
        // No PCRE complaint: these really do hold no cues, which is a different fact from
        // "the regex engine gave up", and the two must not be reported the same way.
        self::assertStringNotContainsString('could not scan', $console);
    }

    // Hostile cue text

    public function testHostileCueTextIsFixedAsProseAndNeverExecutedOrEscaped(): void
    {
        // SubFixer is a text FIXER, so it does reshape a cue. It adds a space after a
        // `$`-adjacent bracket, capitalizes after a period. What it must never do is treat
        // any of this as a command or add escaping of its own, and it must not lose the
        // cue: the run completes and the dangerous substrings are still plainly there.
        [$srtFile] = $this->process(AdversarialCorpus::path('subtitles/hostile-metadata.srt'));

        self::assertCount(1, $srtFile->getLines());
        foreach (['%', '!', 'id', 'DROP TABLE media_files'] as $needle) {
            self::assertStringContainsString($needle, $srtFile->srtText);
        }
        self::assertStringNotContainsString('\\$', $srtFile->srtText);
    }
}
