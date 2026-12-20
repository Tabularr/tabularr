<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Web\Services\SubtitleManager\SubtitleConvertPreview;
use App\Web\Services\Subtitles\LocatedSubtitleSource;
use App\Web\Services\Subtitles\SubtitlePreviewState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleConvertStep;
use Tests\Support\Subtitles\BuildsSubtitlePreview;
use Tests\Support\Subtitles\ConvertPreviewFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Unit\MediaProcessing\Subtitles\Analysis\StyledAssCheckTest;

/**
 * Covers {@see \App\Web\Services\SubtitleManager\SubtitleConvertPreviewer}: each kind is
 * converted with the options and the name its task uses, and an embedded track is cleaned
 * after it converts as its video task does.
 */
final class SubtitleConvertPreviewerTest extends TestCase
{
    use BuildsSubtitleConvertStep;
    use BuildsSubtitlePreview;

    /** A plain ASS track with an ad on its first line. */
    public const string ASS_WITH_AD = "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, BorderStyle\n"
        . "Style: Default,Arial,20,&H00FFFFFF,&H00FFFFFF,&H000F0F0F,&H000F0F0F,0,0,0,0,1\n\n"
        . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: 0,0:00:02.00,0:00:04.00,Default,,0,0,0,,Subtitles by www.opensubtitles.org\n"
        . "Dialogue: 0,0:00:10.00,0:00:12.00,Default,,0,0,0,,{\\an8}Harbor Research Station\n"
        . "Dialogue: 0,0:00:15.00,0:00:18.00,Default,,0,0,0,,{\\i1}The tide table says\\Nwe have until six.{\\i0}\n";

    protected function setUp(): void
    {
        $this->buildLibrary();
        $this->seedTextTrack($this->db, $this->videoId, ['stream_order' => 6, 'track_id' => 7, 'unique_id' => '777', 'format' => 'ASS', 'codec_id' => 'S_TEXT/ASS', 'element_count' => 3, 'title' => 'English', 'language' => 'en', 'language_normalized' => 'EN']);
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAnExternalFileConvertsToTheRunsTargetAsConvertSubtitlesWritesIt(): void
    {
        $path = $this->season . '/Harbor Lights - S01E04 - The Tide Table.en.ass';
        file_put_contents($path, self::ASS_WITH_AD);
        clearstatcache();

        $preview = $this->preview($this->externalKey('.en.ass'), []);

        self::assertSame(SubtitlePreviewState::Ready, $preview->state);
        self::assertSame('ass', $preview->source);
        self::assertSame('srt', $preview->target);
        self::assertNull($preview->cleaned, 'Convert Subtitle Files does not clean.');
        self::assertSame($this->direct(self::ASS_WITH_AD, $path, 'srt'), $preview->afterText());
        self::assertSame(self::ASS_WITH_AD, $preview->sourceText);
        self::assertTrue($preview->fingerprint?->equals(new SourceFingerprint((int) filesize($path), (int) filemtime($path))) ?? false);
    }

    public function testAnSrtFileConvertsToAssInTheRunsStyle(): void
    {
        $style = ['target_format' => 'ass', 'font' => 'Georgia', 'size' => 60, 'text_color' => '#FFD34D'];

        $preview = $this->preview($this->externalKey('.en.srt'), $style);

        self::assertSame('ass', $preview->target);
        self::assertStringContainsString('Style: Default,Georgia,60', $preview->afterText());
        self::assertSame($this->direct(self::SRT_TEXT, $this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt', 'ass', $style), $preview->afterText());
    }

    public function testAnEmbeddedTrackConvertsUnderItsExtractedNameAndIsCleanedAsItsTaskCleans(): void
    {
        $this->extracted([new EmbeddedTextTrack(6, '777', 'S_TEXT/ASS', EmbeddedTextTrackKind::Text, 't6.ass', 'ass')], ['t6.ass' => self::ASS_WITH_AD]);

        $preview = $this->preview($this->embeddedKey('777'), ['target_format' => 'ass', 'clean_subtitle_text' => true]);

        self::assertSame(SubtitlePreviewState::Ready, $preview->state);
        self::assertSame('srt', $preview->target, 'An embedded track converts to SRT whatever the external target is.');
        self::assertNotNull($preview->cleaned);
        self::assertSame(['removed'], array_column($preview->cleaned['changes'], 'kind'));
        $converted = $this->direct(self::ASS_WITH_AD, 'Harbor Lights - S01E04 - The Tide Table_track6_[en].ass', 'srt');
        self::assertSame($converted, $preview->converted['afterText'] ?? null);
        self::assertSame($this->cleaned($converted, 'Harbor Lights - S01E04 - The Tide Table_track6_[en].srt'), $preview->afterText());
        self::assertStringNotContainsString('opensubtitles', $preview->afterText());
    }

    /** @return iterable<string, array{array<string, bool>}> */
    public static function runsThatDoNotClean(): iterable
    {
        yield 'Clean Subtitles After Conversion off' => [['clean_subtitle_text' => false]];
        yield 'the defaults, because cleaning is what the Clean tasks are for' => [[]];
    }

    /** @param array<string, bool> $options */
    #[DataProvider('runsThatDoNotClean')]
    public function testCleanSubtitleFilesOffLeavesTheConvertedTrackAsItIs(array $options): void
    {
        $this->extracted([new EmbeddedTextTrack(6, '777', 'S_TEXT/ASS', EmbeddedTextTrackKind::Text, 't6.ass', 'ass')], ['t6.ass' => self::ASS_WITH_AD]);

        $preview = $this->preview($this->embeddedKey('777'), $options);

        self::assertNull($preview->cleaned);
        self::assertStringContainsString('opensubtitles', $preview->afterText());
    }

    public function testAStyledTrackIsNotConvertedUnlessConvertStyledIsOn(): void
    {
        $this->extracted([new EmbeddedTextTrack(6, '777', 'S_TEXT/ASS', EmbeddedTextTrackKind::Text, 't6.ass', 'ass')], ['t6.ass' => StyledAssCheckTest::STYLED_ASS]);

        $refused = $this->preview($this->embeddedKey('777'), []);
        $converted = $this->preview($this->embeddedKey('777'), ['convert_styled' => true]);

        self::assertSame(SubtitlePreviewState::Failed, $refused->state);
        self::assertSame(NameMark::fromStars('The track uses ASS effects SRT has no form for. *Convert Styled ASS Tracks* is off.'), $refused->reason);
        self::assertSame(SubtitlePreviewState::Ready, $converted->state);
        self::assertSame("1\n00:00:01,000 --> 00:00:03,000\nHarbor sign\n", str_replace("\r\n", "\n", $converted->afterText()));
    }

    public function testATrackNotExtractedYetIsPending(): void
    {
        self::assertSame(SubtitlePreviewState::Pending, $this->preview($this->embeddedKey('777'), [])->state);
    }

    /** @param array<string, mixed> $options */
    private function preview(string $key, array $options): SubtitleConvertPreview
    {
        $located = $this->located($key);

        return $this->convertPreviewer($this->reader(), $this->embeddedStore->root())->preview($located->video, $located->source, $options);
    }

    /** @param array<string, mixed> $style */
    private function direct(string $text, string $name, string $target, array $style = []): string
    {
        $defaults = ['font' => ConvertSubtitles::DEFAULT_FONT, 'size' => ConvertSubtitles::DEFAULT_SIZE, 'text_color' => ConvertSubtitles::DEFAULT_TEXT_COLOR,
            'outline' => ConvertSubtitles::DEFAULT_OUTLINE, 'shadow' => ConvertSubtitles::DEFAULT_SHADOW, 'bottom_margin' => ConvertSubtitles::DEFAULT_BOTTOM_MARGIN];
        $result = ConvertPreviewFactory::real()->fromText($text, $name, $target, [...$defaults, ...$style]);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue()['afterText'];
    }

    private function cleaned(string $text, string $name): string
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [$preview] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));
        $result = $preview->fromText($text, $name, SubtitleCleaningOptions::fromValues([], false));
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue()['afterText'];
    }

    private function located(string $key): LocatedSubtitleSource
    {
        $located = $this->locator()->locate($key);
        self::assertTrue($located->isSuccess(), $located->getMessage());

        return $located->getValue();
    }
}
