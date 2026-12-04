<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Subtitles;

use App\Config\SettingsRegistry;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\Web\Http\Response;
use App\Web\Services\Subtitles\LocatedSubtitleSource;
use App\Web\Services\Subtitles\SubtitlePreviewState;
use App\Web\Services\Subtitles\SubtitleSourceFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitlePreview;

/**
 * Covers {@see \App\Web\Services\Subtitles\SubtitlePreviewReader}: the cues of each kind of
 * source, the reason when there are none, and the file behind each.
 */
final class SubtitlePreviewReaderTest extends TestCase
{
    use BuildsSubtitlePreview;

    protected function setUp(): void
    {
        $this->buildLibrary();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAnExternalSrtReadsAsCuesWithItsFileAndSize(): void
    {
        $content = $this->reader()->read($this->located($this->externalKey('.en.srt')));

        self::assertSame(SubtitlePreviewState::Ready, $content->state);
        self::assertSame(['The tide table says', '[bell ringing]'], array_map(static fn(Cue $cue): string => $cue->text, $content->cues->cues));
        self::assertTrue($content->cues->cues[0]->italic);
        self::assertTrue($content->cues->cues[1]->soundDescription);
        self::assertSame($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt', $content->textPath);
        self::assertSame(strlen(self::SRT_TEXT), $content->bytes);
        self::assertFalse($content->legacyEncoding);
    }

    public function testAFileThatIsNotUtf8IsReadAndMarked(): void
    {
        $content = $this->reader()->read($this->located($this->externalKey('.fr.srt')));

        self::assertSame(SubtitlePreviewState::Ready, $content->state);
        self::assertSame('La marée', $content->cues->cues[0]->text);
        self::assertTrue($content->legacyEncoding);
    }

    /** A file in UTF-16 is not UTF-8 either, although a clean of it no longer counts its decoding as a change. */
    public function testAUtf16FileIsReadAndMarked(): void
    {
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt', "\xFF\xFE" . mb_convert_encoding(self::SRT_TEXT, 'UTF-16LE', 'UTF-8'));

        $content = $this->reader()->read($this->located($this->externalKey('.en.srt')));

        self::assertSame(SubtitlePreviewState::Ready, $content->state);
        self::assertSame('The tide table says', $content->cues->cues[0]->text);
        self::assertTrue($content->legacyEncoding);
    }

    public function testAnExternalPgsStreamReadsAsTimingWithTheStreamForThePlayer(): void
    {
        $content = $this->reader()->read($this->located($this->externalKey('.en.sup')));

        self::assertSame(SubtitlePreviewState::Ready, $content->state);
        self::assertSame([[1000, 2000]], array_map(static fn(Cue $cue): array => [$cue->startMs, $cue->endMs], $content->cues->cues));
        self::assertSame([1], array_column($content->cues->cues, 'index'));
        self::assertSame('', $content->cues->cues[0]->text);
        self::assertNull($content->textPath);
        self::assertSame($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.sup', $content->imagePath);
    }

    /**
     * The timing comes from the one handle opened and proved at the stream's real path, so a
     * stream swapped for a link to another file after its check is not read.
     */
    public function testAPgsStreamSwappedForALinkAfterItsCheckIsNotRead(): void
    {
        $sup = $this->season . '/Harbor Lights - S01E04 - The Tide Table.en.sup';
        $outside = $this->createTemporaryFile('subtitle-preview-outside', 'outside.sup');
        file_put_contents($outside, self::PGS_STREAM . self::PGS_STREAM);
        $this->onRoots = static function () use ($sup, $outside): void {
            unlink($sup);
            if (!@symlink($outside, $sup)) {
                self::markTestSkipped('Cannot create a file symlink here.');
            }
        };

        $content = $this->reader()->read($this->located($this->externalKey('.en.sup')));

        self::assertSame(SubtitlePreviewState::Failed, $content->state);
        self::assertSame('The file cannot be read.', $content->reason);
    }

    public function testAVobSubFileHasNoCuesAndSaysWhy(): void
    {
        $content = $this->reader()->read($this->located($this->externalKey('.idx')));

        self::assertSame(SubtitlePreviewState::Unreadable, $content->state);
        self::assertSame('The preview cannot read VobSub subtitles, which are pictures.', $content->reason);
    }

    public function testAnExternalFileRemovedAfterTheListingFailsWithTheReason(): void
    {
        $located = $this->located($this->externalKey('.en.srt'));
        unlink($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt');

        $content = $this->reader()->read($located);

        self::assertSame(SubtitlePreviewState::Failed, $content->state);
        self::assertSame('The file is no longer beside the video.', $content->reason);
    }

    /** A link to a file outside every library is neither read nor handed to a route. */
    public function testAnExternalFileThatLinksOutsideEveryLibraryIsNotRead(): void
    {
        $outside = dirname($this->library) . '/outside.srt';
        file_put_contents($outside, self::SRT_TEXT);
        $this->linkSubtitle($outside, '.de.srt');
        $located = $this->located($this->externalKey('.de.srt'));

        $content = $this->reader()->read($located);
        $file = $this->reader()->file($located);

        self::assertSame(SubtitlePreviewState::Failed, $content->state);
        self::assertSame('The file is a link to a file outside every library, which the preview does not read.', $content->reason);
        self::assertInstanceOf(Response::class, $file);
        self::assertSame(403, $file->getStatusCode());
    }

    /** A link inside the library reads as the file it names, from its real path. */
    public function testAnExternalFileThatLinksInsideTheLibraryIsRead(): void
    {
        $target = $this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt';
        $this->linkSubtitle($target, '.de.srt');
        $located = $this->located($this->externalKey('.de.srt'));

        $content = $this->reader()->read($located);
        $file = $this->reader()->file($located);

        self::assertSame(SubtitlePreviewState::Ready, $content->state, $content->reason);
        self::assertSame(['The tide table says', '[bell ringing]'], array_map(static fn(Cue $cue): string => $cue->text, $content->cues->cues));
        self::assertInstanceOf(SubtitleSourceFile::class, $file);
        self::assertSame(realpath($target), $file->path);
        self::assertTrue($file->resolved);
    }

    public function testAFileOverTheSizeLimitIsNotRead(): void
    {
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt', str_repeat("\n", SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES + 1));

        $content = $this->reader()->read($this->located($this->externalKey('.en.srt')));

        self::assertSame(SubtitlePreviewState::Unreadable, $content->state);
        self::assertStringContainsString('larger than 16 MB', $content->reason);
    }

    /** The size limit is inclusive, so a blank file exactly at the limit is read. */
    public function testAFileExactlyAtTheSizeLimitIsRead(): void
    {
        $bytes = SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES;
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt', str_repeat(' ', $bytes));

        $content = $this->reader()->read($this->located($this->externalKey('.en.srt')));

        self::assertSame(SubtitlePreviewState::Ready, $content->state, $content->reason);
        self::assertSame($bytes, $content->bytes);
        self::assertSame(0, $content->cues->count());
    }

    public function testAnEmbeddedTrackNotYetExtractedIsPendingAndStartsAnExtraction(): void
    {
        $content = $this->reader()->read($this->located($this->embeddedKey('333')));

        self::assertSame(SubtitlePreviewState::Pending, $content->state);
        self::assertCount(1, $this->extractionsStarted);
    }

    public function testAnExtractedTextTrackReadsFromTheCache(): void
    {
        $this->extracted([new EmbeddedTextTrack(2, '333', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't2.srt', 'srt')], ['t2.srt' => "\xEF\xBB\xBF" . self::SRT_TEXT]);

        $content = $this->reader()->read($this->located($this->embeddedKey('333')));

        self::assertSame(SubtitlePreviewState::Ready, $content->state);
        self::assertSame(2, $content->cues->count());
        self::assertStringEndsWith('t2.srt', (string) $content->textPath);
        self::assertSame(strlen(self::SRT_TEXT) + 3, $content->bytes);
    }

    public function testAnExtractedPgsTrackReadsAsTimingWithItsKeptStream(): void
    {
        $this->extracted(
            [new EmbeddedTextTrack(4, '555', 'S_HDMV/PGS', EmbeddedTextTrackKind::Timing, 't4.timing.json', 'sup', 't4.sup')],
            ['t4.timing.json' => '[[1000,2000],[5000,6000]]', 't4.sup' => self::PGS_STREAM],
        );

        $content = $this->reader()->read($this->located($this->embeddedKey('555')));

        self::assertSame(SubtitlePreviewState::Ready, $content->state);
        self::assertSame(2, $content->cues->count());
        self::assertNull($content->textPath);
        self::assertStringEndsWith('t4.sup', (string) $content->imagePath);
    }

    public function testAPgsTrackWhoseStreamWasNotKeptHasTimingAlone(): void
    {
        $this->extracted(
            [new EmbeddedTextTrack(4, '555', 'S_HDMV/PGS', EmbeddedTextTrackKind::Timing, 't4.timing.json', 'sup')],
            ['t4.timing.json' => '[[1000,2000]]'],
        );

        $content = $this->reader()->read($this->located($this->embeddedKey('555')));

        self::assertSame(SubtitlePreviewState::Ready, $content->state);
        self::assertNull($content->imagePath);
    }

    public function testATrackTheCacheCannotReadSaysWhy(): void
    {
        $this->extracted([new EmbeddedTextTrack(5, '666', 'S_VOBSUB', EmbeddedTextTrackKind::Unsupported)], []);

        $content = $this->reader()->read($this->located($this->embeddedKey('666')));

        self::assertSame(SubtitlePreviewState::Unreadable, $content->state);
        self::assertSame('The preview cannot read VobSub subtitles, which are pictures.', $content->reason);
    }

    public function testATrackMissingFromTheExtractionFails(): void
    {
        $this->extracted([], []);

        $content = $this->reader()->read($this->located($this->embeddedKey('333')));

        self::assertSame(SubtitlePreviewState::Failed, $content->state);
        self::assertStringContainsString('no longer holds this track', $content->reason);
    }

    public function testTheFileBehindEachKindOfSource(): void
    {
        $reader = $this->reader();

        $srt = $reader->file($this->located($this->externalKey('.en.srt')));
        $sup = $reader->file($this->located($this->externalKey('.en.sup')));
        $pending = $reader->file($this->located($this->embeddedKey('333')));

        self::assertInstanceOf(SubtitleSourceFile::class, $srt);
        self::assertFalse($srt->isImage);
        self::assertInstanceOf(SubtitleSourceFile::class, $sup);
        self::assertTrue($sup->isImage);
        self::assertNull($reader->file($this->located($this->externalKey('.idx'))));
        self::assertNull($pending);
    }

    public function testTheFileOfAnExtractedTrackIsItsCachedCopy(): void
    {
        $this->extracted([
            new EmbeddedTextTrack(2, '333', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't2.srt', 'srt'),
            new EmbeddedTextTrack(4, '555', 'S_HDMV/PGS', EmbeddedTextTrackKind::Timing, 't4.timing.json', 'sup', 't4.sup'),
            new EmbeddedTextTrack(5, '666', 'S_VOBSUB', EmbeddedTextTrackKind::Unsupported),
        ], ['t2.srt' => self::SRT_TEXT, 't4.timing.json' => '[[1000,2000]]', 't4.sup' => self::PGS_STREAM]);
        $reader = $this->reader();

        $text = $reader->file($this->located($this->embeddedKey('333')));
        $image = $reader->file($this->located($this->embeddedKey('555')));

        self::assertInstanceOf(SubtitleSourceFile::class, $text);
        self::assertFalse($text->isImage);
        self::assertStringEndsWith('t2.srt', $text->path);
        self::assertInstanceOf(SubtitleSourceFile::class, $image);
        self::assertTrue($image->isImage);
        self::assertStringEndsWith('t4.sup', $image->path);
        self::assertNull($reader->file($this->located($this->embeddedKey('666'))));
    }

    private function located(string $key): LocatedSubtitleSource
    {
        $located = $this->locator()->locate($key);
        self::assertTrue($located->isSuccess(), $located->getMessage());

        return $located->getValue();
    }
}
