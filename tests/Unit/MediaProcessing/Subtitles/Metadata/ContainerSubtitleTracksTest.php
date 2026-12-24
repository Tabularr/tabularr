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
use App\MediaProcessing\Subtitles\Dvd\DvdFolder;
use App\MediaProcessing\Subtitles\Dvd\DvdSubtitles;
use App\MediaProcessing\Subtitles\Dvd\DvdSubtitleStream;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\ContainerTrackFailure;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFactory;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFromStreamsFactory;
use App\MediaProcessing\Subtitles\SubtitleTrack;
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
    private DvdFolder $dvdFolder;

    protected function setUp(): void
    {
        $this->mediainfo = self::createStub(MediaInfoService::class);
        $this->ffprobe = self::createStub(FfprobeClient::class);
        $this->dvdFolder = new DvdFolder();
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

    /**
     * ffprobe lists no subtitle that starts after the first seconds of a VOB, so the tracks of a DVD
     * are those its IFO file and the VOB give, for a task that reads image-based subtitles alone.
     */
    public function testAVobOfADvdHasTheTracksItsIfoFileDescribes(): void
    {
        $this->isAVob();
        $this->dvdFolder = self::createStub(DvdFolder::class);
        $this->dvdFolder->method('subtitlesOf')->willReturn(new DvdSubtitles([
            new DvdSubtitleStream(0x20, 'en', array_fill(0, 16, 0), 576),
            new DvdSubtitleStream(0x22, '', array_fill(0, 16, 0), 576),
        ]));

        $tracks = $this->reader()->read(new TaskRunFile($this->video), withDvb: true)->getValue();

        self::assertInstanceOf(SubtitleTrackCollection::class, $tracks);
        self::assertSame([[0, 'en', 'idx', 0x20], [1, '', 'idx', 0x22]], array_map(
            static fn(SubtitleTrack $track): array => [$track->getId(), $track->getLanguage(), $track->getExtension(), $track->getDvdStream()?->substream],
            $tracks->toArray(),
        ));
        self::assertCount(0, $this->reader()->read(new TaskRunFile($this->video))->getValue());
    }

    /** With no IFO file, the tracks MediaInfo lists are named with why they cannot be read, though ffprobe lists none. */
    public function testAVobWithNoIfoFileNamesTheMissingFileOnEachTrack(): void
    {
        $this->isAVob();

        $tracks = $this->reader()->read(new TaskRunFile($this->video), withDvb: true)->getValue();

        self::assertInstanceOf(SubtitleTrackCollection::class, $tracks);
        self::assertCount(2, $tracks);
        foreach ($tracks as $track) {
            self::assertNull($track->getDvdStream());
            self::assertSame('A DVD keeps the language and the colors of its subtitles in its IFO file, and VTS_01_0.IFO is not beside the VOB file.', $track->getDvdGap());
        }
    }

    private function isAVob(): void
    {
        $this->video = dirname($this->video) . DIRECTORY_SEPARATOR . 'VTS_01_1.VOB';
        file_put_contents($this->video, 'vob bytes');
        $this->storedAs(new MediaInfoGeneral(sourceMtime: (int) filemtime($this->video), sourceSize: 9), [new MediaInfoText(format: 'RLE'), new MediaInfoText(format: 'RLE')]);
        $this->ffprobe->method('subtitleStreams')->willReturn(Result::successWithArray([]));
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

        return new ContainerSubtitleTracks($this->mediainfo, $this->ffprobe, $factory, self::createStub(ResultHandler::class), $this->dvdFolder);
    }
}
