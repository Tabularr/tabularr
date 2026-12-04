<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis;

use App\MediaProcessing\Subtitles\Analysis\AssStyling;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\StyledAssCheckFactory;
use Tests\Support\Subtitles\SubtitleSourceBuilder;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see \App\MediaProcessing\Subtitles\Analysis\StyledAssCheck} over a real embedded
 * text cache and the real ASS parser and analyzer.
 */
final class StyledAssCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public const string PLAIN_ASS = "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, BorderStyle\n"
        . "Style: Default,Arial,20,&H00FFFFFF,&H00FFFFFF,&H000F0F0F,&H000F0F0F,0,0,0,0,1\n\n"
        . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: 0,0:00:01.00,0:00:03.00,Default,,0,0,0,,Hello there\n"
        . "Dialogue: 0,0:00:04.00,0:00:06.00,Default,,0,0,0,,{\\i1}General Kenobi{\\i0}\n";

    public const string STYLED_ASS = "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, BorderStyle\n"
        . "Style: Default,Arial,20,&H00FFFFFF,&H00FFFFFF,&H000F0F0F,&H000F0F0F,0,0,0,0,1\n\n"
        . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: 0,0:00:01.00,0:00:03.00,Default,,0,0,0,,{\\move(0,0,100,100)}Harbor sign\n";

    private string $cacheDirectory;
    private string $video;

    protected function setUp(): void
    {
        $this->cacheDirectory = $this->createTemporaryDirectory('styled-ass-cache');
        $this->video = $this->createTemporaryFile('styled-ass-video', 'Show - S01E04.mkv');
        file_put_contents($this->video, 'video bytes');
    }

    public function testATrackNotYetExtractedIsUnknownAndStartsNothing(): void
    {
        $check = StyledAssCheckFactory::over($this->cacheDirectory);

        self::assertNull($check->stylingOf(SubtitleSourceBuilder::embedded(4, $this->video, SubtitleFormat::Ass)));
        self::assertSame([], (new EmbeddedTextStore($this->cacheDirectory))->keys());
    }

    public function testAnExternalFileOrAnotherFormatIsPlain(): void
    {
        $check = StyledAssCheckFactory::over($this->cacheDirectory);

        self::assertSame(AssStyling::Plain, $check->stylingOf(SubtitleSourceBuilder::external(4, '/tv/Show - S01E04.en.ass')));
        self::assertSame(AssStyling::Plain, $check->stylingOf(SubtitleSourceBuilder::embedded(4, $this->video, SubtitleFormat::WebVtt)));
    }

    public function testAnExtractedTrackIsJudgedByTheTasksAnalyzer(): void
    {
        $this->extract(self::STYLED_ASS, 2, '111');
        $check = StyledAssCheckFactory::over($this->cacheDirectory);

        self::assertSame(AssStyling::NonStandardTags, $check->stylingOf(SubtitleSourceBuilder::embedded(4, $this->video, SubtitleFormat::Ass)));
    }

    public function testAPlainTrackIsPlain(): void
    {
        $this->extract(self::PLAIN_ASS, 2, '111');

        self::assertSame(
            AssStyling::Plain,
            StyledAssCheckFactory::over($this->cacheDirectory)->stylingOf(SubtitleSourceBuilder::embedded(4, $this->video, SubtitleFormat::Ass)),
        );
    }

    public function testTheFindingIsKeptBesideTheTrackAndReadBack(): void
    {
        $path = $this->extract(self::STYLED_ASS, 2, '111');
        $check = StyledAssCheckFactory::over($this->cacheDirectory);
        $source = SubtitleSourceBuilder::embedded(4, $this->video, SubtitleFormat::Ass);
        $check->stylingOf($source);

        // The text changes under the kept finding, which stands for the extraction it was read from.
        file_put_contents($path, self::PLAIN_ASS);

        self::assertSame('non_standard_tags', file_get_contents($path . '.styling'));
        self::assertSame(AssStyling::NonStandardTags, $check->stylingOf($source));
    }

    public function testAnUnreadableFileIsUnknown(): void
    {
        self::assertNull(StyledAssCheckFactory::over($this->cacheDirectory)->stylingOfFile($this->cacheDirectory . '/missing.ass'));
    }

    /** Writes a finished extraction of the video holding one ASS track, and returns the track's path. */
    private function extract(string $text, int $streamOrder, string $uniqueId): string
    {
        $store = new EmbeddedTextStore($this->cacheDirectory);
        $key = EmbeddedTextKey::forFile(4, $this->video);
        self::assertNotNull($key);
        $track = new EmbeddedTextTrack($streamOrder, $uniqueId, 'S_TEXT/ASS', EmbeddedTextTrackKind::Text, 't' . $streamOrder . '.ass', 'ass');
        self::assertTrue($store->ensureEntryDirectory($key));
        $path = $store->trackPath($key, $track);
        file_put_contents($path, $text);
        self::assertTrue($store->writeManifest(EmbeddedTextManifest::fromExtraction($key, [$track], 1))->isSuccess());

        return $path;
    }
}
