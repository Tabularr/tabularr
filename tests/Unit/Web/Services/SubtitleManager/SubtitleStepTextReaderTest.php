<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\Web\Services\SubtitleManager\SubtitleStepText;
use App\Web\Services\Subtitles\SubtitlePreviewState;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleCleanStep;
use Tests\Support\Subtitles\BuildsSubtitlePreview;

/**
 * Covers {@see \App\Web\Services\SubtitleManager\SubtitleStepTextReader}: an external file is
 * read and dated by itself, and an embedded track comes from the embedded text cache, dated
 * by its video.
 */
final class SubtitleStepTextReaderTest extends TestCase
{
    use BuildsSubtitleCleanStep;
    use BuildsSubtitlePreview;

    protected function setUp(): void
    {
        $this->buildLibrary();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAnExternalFileIsReadAndDatedByItself(): void
    {
        $path = $this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt';

        $read = $this->read($this->externalKey('.en.srt'));

        self::assertTrue($read->isRead());
        self::assertSame([self::SRT_TEXT, $path, 'srt'], [$read->text, $read->path, $read->extension]);
        self::assertEquals((new SourceFingerprint((int) filesize($path), (int) filemtime($path)))->ofText($read->text, 'srt'), $read->fingerprint);
    }

    /**
     * A track of a copy that waits in Staged Files is read out of the copy in its own format, and
     * dated by the copy as it is now, for the Edit step to show it as the run left it.
     */
    public function testATrackOfAWaitingCopyIsReadOutOfTheCopyAndDatedByIt(): void
    {
        mkdir($this->season . '/.tmp');
        $copy = $this->season . '/.tmp/Harbor Lights - S01E04 - The Tide Table.mkv';
        file_put_contents($copy, 'copy');
        $source = (new \App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory())->waitingTrack(
            new \App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack(41, 12, $this->season . '/Harbor Lights - S01E04 - The Tide Table.mkv', $copy, 2, 'Signs', 'eng', 'en', 'ass', false, false, new SourceFingerprint(1, 1)),
        );
        $trackText = self::createMock(\App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText::class);
        $trackText->expects(self::once())->method('read')->with($copy, 2, 'ass')->willReturn(\App\Core\Models\Result::successWithString('[Script Info]'));

        $read = $this->stepTextReader($this->reader(), $this->library, $trackText)->readWaitingTrack($source);

        self::assertTrue($read->isRead(), $read->reason);
        self::assertSame(['[Script Info]', $copy, 'ass'], [$read->text, $read->path, $read->extension]);
        self::assertEquals((new SourceFingerprint(4, (int) filemtime($copy)))->ofText('[Script Info]', 'ass'), $read->fingerprint);
    }

    public function testAFileGoneFromBesideItsVideoSaysSo(): void
    {
        $key = $this->externalKey('.en.srt');
        $located = $this->locator()->locate($key);
        self::assertTrue($located->isSuccess(), $located->getMessage());
        unlink($located->getValue()->source->path);

        $read = $this->stepTextReader($this->reader(), $this->library)->read($located->getValue()->video, $located->getValue()->source);

        self::assertSame(SubtitlePreviewState::Failed, $read->state);
        self::assertSame('The file is no longer beside the video.', $read->reason);
    }

    public function testALinkToAFileOutsideEveryLibraryIsNotRead(): void
    {
        $outside = dirname($this->library) . '/outside.srt';
        file_put_contents($outside, "1\n00:00:01,000 --> 00:00:02,000\nNot in a library\n");
        if (!@symlink($outside, $this->season . '/Harbor Lights - S01E04 - The Tide Table.fr.srt')) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }

        $read = $this->read($this->externalKey('.fr.srt'));

        self::assertSame(SubtitlePreviewState::Failed, $read->state);
        self::assertSame('The file is a link to a file outside every library, which the preview does not read.', $read->reason);
        self::assertSame('', $read->text);
    }

    public function testAFileNoLibraryRootHoldsIsNotRead(): void
    {
        $other = dirname($this->library) . '/other-library';
        mkdir($other);
        $located = $this->locator()->locate($this->externalKey('.en.srt'));
        self::assertTrue($located->isSuccess(), $located->getMessage());

        $read = $this->stepTextReader($this->reader(), $other)->readExternal($located->getValue()->source);

        self::assertSame(SubtitlePreviewState::Failed, $read->state);
        self::assertSame('The file is a link to a file outside every library, which the preview does not read.', $read->reason);
    }

    public function testALinkToAFileInsideTheLibraryIsReadFromItsTarget(): void
    {
        $target = $this->library . '/shared.srt';
        file_put_contents($target, self::SRT_TEXT);
        if (!@symlink($target, $this->season . '/Harbor Lights - S01E04 - The Tide Table.fr.srt')) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }

        $read = $this->read($this->externalKey('.fr.srt'));

        self::assertTrue($read->isRead(), $read->reason);
        self::assertSame(self::SRT_TEXT, $read->text);
    }

    public function testAnEmbeddedTrackIsPendingUntilExtractedAndThenReadFromTheCache(): void
    {
        self::assertSame(SubtitlePreviewState::Pending, $this->read($this->embeddedKey('333'))->state);

        $this->extracted([new EmbeddedTextTrack(2, '333', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't2.srt', 'srt')], ['t2.srt' => self::SRT_TEXT]);
        $read = $this->read($this->embeddedKey('333'));

        self::assertTrue($read->isRead());
        self::assertSame([self::SRT_TEXT, 'srt'], [$read->text, $read->extension]);
        self::assertStringEndsWith('t2.srt', $read->path);
        self::assertNotNull($read->fingerprint, 'A track is dated by its video.');
    }

    private function read(string $key): SubtitleStepText
    {
        $located = $this->locator()->locate($key);
        self::assertTrue($located->isSuccess(), $located->getMessage());

        return $this->stepTextReader($this->reader(), $this->library)->read($located->getValue()->video, $located->getValue()->source);
    }
}
