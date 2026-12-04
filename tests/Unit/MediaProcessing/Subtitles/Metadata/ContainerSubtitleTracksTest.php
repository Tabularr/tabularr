<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Metadata;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\ContainerTrackFailure;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFactory;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFromStreamsFactory;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;

final class ContainerSubtitleTracksTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MediaInfoService&Stub $mediainfo;
    private FfprobeClient&Stub $ffprobe;
    private string $video;

    protected function setUp(): void
    {
        $this->mediainfo = self::createStub(MediaInfoService::class);
        $this->ffprobe = self::createStub(FfprobeClient::class);
        $this->video = $this->createTemporaryDirectory('container-tracks') . DIRECTORY_SEPARATOR . 'Movie.mp4';
        file_put_contents($this->video, 'mp4 bytes');
    }

    public function testAFreshRecordGivesTheStreamsNamedByMediaInfo(): void
    {
        $this->storedAs(new MediaInfoGeneral(sourceMtime: (int) filemtime($this->video), sourceSize: 9), [
            new MediaInfoText(trackId: 3, format: 'Timed Text', codecId: 'tx3g', language: 'fr'),
        ]);
        $this->ffprobe->method('subtitleStreams')->willReturn(Result::successWithArray([
            ['index' => 2, 'codec_name' => 'mov_text', 'codec_tag_string' => 'tx3g', 'id' => '0x3'],
        ]));

        $result = $this->reader()->read(new TaskRunFile($this->video));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $tracks = $result->getValue();
        self::assertInstanceOf(SubtitleTrackCollection::class, $tracks);
        self::assertSame(['fr'], array_map(static fn($track): string => $track->getLanguage(), $tracks->toArray()));
    }

    public function testARecordOlderThanTheFileIsRefusedByName(): void
    {
        $this->storedAs(new MediaInfoGeneral(sourceMtime: (int) filemtime($this->video) - 60, sourceSize: 9));
        $ffprobe = $this->createMock(FfprobeClient::class);
        $ffprobe->expects($this->never())->method('subtitleStreams');
        $this->ffprobe = $ffprobe;

        $result = $this->reader()->read(new TaskRunFile($this->video));

        self::assertTrue($result->isFailure());
        self::assertSame(ContainerTrackFailure::StaleMediaInfo, $result->getFailureReason());
    }

    public function testARecordOfAnotherSizeIsRefused(): void
    {
        $this->storedAs(new MediaInfoGeneral(sourceMtime: (int) filemtime($this->video), sourceSize: 8));

        self::assertSame(ContainerTrackFailure::StaleMediaInfo, $this->reader()->read(new TaskRunFile($this->video))->getFailureReason());
    }

    public function testARecordWithNoGeneralTrackIsRefused(): void
    {
        $this->mediainfo->method('getMediaInfo')->willReturn(Result::successWithObject(new MediaInfoRecord()));

        self::assertSame(ContainerTrackFailure::StaleMediaInfo, $this->reader()->read(new TaskRunFile($this->video))->getFailureReason());
    }

    public function testAnUnreadableRecordOrProbeIsAPlainFailure(): void
    {
        $this->mediainfo->method('getMediaInfo')->willReturn(Result::commandFailure('no record'));
        $result = $this->reader()->read(new TaskRunFile($this->video));
        self::assertTrue($result->isFailure());
        self::assertNull($result->getFailureReason());

        $this->mediainfo = self::createStub(MediaInfoService::class);
        $this->storedAs(new MediaInfoGeneral(sourceMtime: (int) filemtime($this->video), sourceSize: 9));
        $this->ffprobe->method('subtitleStreams')->willReturn(Result::commandFailure('ffprobe failed'));
        $result = $this->reader()->read(new TaskRunFile($this->video));
        self::assertTrue($result->isFailure());
        self::assertNull($result->getFailureReason());
    }

    /** @param list<MediaInfoText> $textTracks */
    private function storedAs(MediaInfoGeneral $general, array $textTracks = []): void
    {
        $this->mediainfo->method('getMediaInfo')->willReturn(Result::successWithObject(new MediaInfoRecord(general: $general, textTracks: $textTracks)));
    }

    private function reader(): ContainerSubtitleTracks
    {
        $temps = TempPathProviderFactory::under($this->createTemporaryDirectory('tracks'));
        $factory = new SubtitleTrackFromStreamsFactory($temps, self::createStub(LoggerInterface::class), new SubtitleTrackFactory(), new TaskRunFileFactory());

        return new ContainerSubtitleTracks($this->mediainfo, $this->ffprobe, $factory, self::createStub(ResultHandler::class));
    }
}
