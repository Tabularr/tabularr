<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cues;

use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class CueListLoaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SRT = "1\n00:00:01,000 --> 00:00:02,500\n<i>The tide table says</i>\nwe have until six.\n\n"
        . "2\n00:01:00,250 --> 00:01:03,000\n[distant bell ringing]\n";

    private const string ASS = "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\n"
        . "Format: Name, Fontname, Fontsize\nStyle: Default,Arial,20\n\n[Events]\n"
        . "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: 0,0:00:01.00,0:00:02.50,Default,,0,0,0,,{\\i1}Whisper{\\i0}\\Nnow\n"
        . "Dialogue: 0,0:00:03.00,0:00:04.00,Default,,0,0,0,,Plain, with a comma\n";

    private const string VTT = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nFirst\n\n00:00:03.000 --> 00:00:04.500\nSecond\n";

    public function testReadsSrtTextIntoCues(): void
    {
        $cues = $this->load(self::SRT, 'srt');

        self::assertSame(2, $cues->count());
        self::assertSame([1, 2], array_map(static fn(Cue $cue): int => $cue->index, $cues->cues));
        self::assertSame(1000, $cues->cues[0]->startMs);
        self::assertSame(2500, $cues->cues[0]->endMs);
        self::assertSame("The tide table says\nwe have until six.", $cues->cues[0]->text);
        self::assertFalse($cues->cues[0]->italic);
        self::assertSame(60250, $cues->cues[1]->startMs);
        self::assertTrue($cues->cues[1]->soundDescription);
    }

    public function testReadsAssTextIntoCues(): void
    {
        $cues = $this->load(self::ASS, 'ass');

        self::assertSame(2, $cues->count());
        self::assertSame("Whisper\nnow", $cues->cues[0]->text);
        self::assertFalse($cues->cues[0]->italic);
        self::assertSame('Plain, with a comma', $cues->cues[1]->text);
        self::assertSame(3000, $cues->cues[1]->startMs);
    }

    /** An ASS Comment event is read as a cue that no player shows, so the audio check does not count it as a spoken line. */
    public function testReadsAnAssCommentEventAsACueNoPlayerShows(): void
    {
        $cues = $this->load(self::ASS . "Comment: 0,0:23:41.26,0:23:43.26,Default,,0,0,0,,OP\n", 'ass');

        self::assertSame(3, $cues->count());
        self::assertSame([true, true, false], array_map(static fn(Cue $cue): bool => $cue->shown, $cues->cues));
    }

    public function testReadsSsaWithTheAssRule(): void
    {
        self::assertSame(2, $this->load(self::ASS, 'ssa')->count());
    }

    public function testReadsWebVttTextIntoCues(): void
    {
        $cues = $this->load(self::VTT, 'vtt');

        self::assertSame(['First', 'Second'], array_map(static fn(Cue $cue): string => $cue->text, $cues->cues));
        self::assertSame(4500, $cues->cues[1]->endMs);
    }

    public function testEmptyTextIsAnEmptyListNotAFailure(): void
    {
        self::assertTrue($this->load("  \n", 'srt')->isEmpty());
    }

    public function testLegacyEncodingIsNormalizedBeforeParsing(): void
    {
        $cp1252 = "1\n00:00:01,000 --> 00:00:02,000\nCaf\xE9\n";

        self::assertSame('Café', $this->load($cp1252, 'srt')->cues[0]->text);
    }

    public function testRefusesAFormatItCannotRead(): void
    {
        $result = CueListLoaderFactory::real()->fromText('anything', 'sup');

        self::assertTrue($result->isFailure());
        self::assertFalse(CueListLoader::canRead('sup'));
        self::assertTrue(CueListLoader::canRead('.SRT'));
    }

    public function testReadsAFileFromDisk(): void
    {
        $path = $this->createTemporaryDirectory('cue-loader') . '/Show.en.srt';
        file_put_contents($path, self::SRT);

        $result = CueListLoaderFactory::real()->fromPath($path);

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue()->count());
    }

    public function testAMissingFileIsAFailure(): void
    {
        $result = CueListLoaderFactory::real()->fromPath($this->createTemporaryDirectory('cue-loader') . '/gone.srt');

        self::assertTrue($result->isFailure());
    }

    /** Linux and macOS open a folder and read it as empty, which is no empty subtitle. */
    public function testAFolderNamedLikeASubtitleIsAFailure(): void
    {
        $path = $this->createTemporaryDirectory('cue-loader') . '/Show.en.srt';
        mkdir($path);

        $result = CueListLoaderFactory::real()->fromPath($path);

        self::assertTrue($result->isFailure());
        self::assertSame('Cannot read ' . PathNormalizer::forDisplay($path) . '.', $result->getMessage());
    }

    public function testAFileWithAnUnreadableExtensionIsRefusedBeforeItIsRead(): void
    {
        $result = CueListLoaderFactory::real()->fromPath('/nowhere/Show.en.sup');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Show.en.sup', $result->getMessage());
    }

    private function load(string $text, string $extension): CueList
    {
        $result = CueListLoaderFactory::real()->fromText($text, $extension);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
