<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCachePruner;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\ImageTrackCopier;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\ImageTracks;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Ocr\CueImageMap;
use App\MediaProcessing\Subtitles\Ocr\CueImages;
use App\MediaProcessing\Subtitles\Ocr\DvbSubReader;
use App\MediaProcessing\Subtitles\Ocr\PgsReader;
use App\MediaProcessing\Subtitles\Ocr\VobSubReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\PictureTrackBytes;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Extraction/EmbeddedText/ImageTracks.php
 *
 * A track the index of the video holds is ready at once, any other waits for the worker, and no image is
 * drawn for a video that changed since its track was copied.
 */
final class ImageTracksTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private EmbeddedTextStore $store;
    private string $video;
    private CueImages $images;

    /** @var list<string> the entries the worker was started for */
    private array $launched = [];

    protected function setUp(): void
    {
        $this->store = new EmbeddedTextStore($this->createTemporaryDirectory('image-tracks'));
        $this->video = $this->createTemporaryDirectory('image-tracks-video') . '/Movie.mkv';
        file_put_contents($this->video, 'video');
        $this->images = new CueImages(new PgsReader(), new VobSubReader(), new DvbSubReader());
    }

    public function testATrackTheIndexHoldsIsReadyAtOnceAndItsImagesAreDrawn(): void
    {
        $tracks = $this->tracks(fn(string $directory): Result => $this->copyInto($directory));

        $lookup = $tracks->lookup(8, $this->video, 2, 4, SubtitleFormat::Pgs);

        self::assertSame(EmbeddedTextState::Ready, $lookup->state);
        self::assertCount(2, $lookup->map->cues ?? []);
        self::assertSame([], $this->launched);
        self::assertSame([1], array_keys($tracks->draw(8, $this->video, 2, [1, 7])?->getValue() ?? []));
        self::assertNull($tracks->draw(8, $this->video, 3, [1]), 'Another track of the video is not copied.');
        file_put_contents($this->video, 'another video');
        self::assertNull($tracks->draw(8, $this->video, 2, [1]), 'The video changed since.');
    }

    public function testAnyOtherTrackWaitsForTheWorkerAndIsAskedForOnce(): void
    {
        $tracks = $this->tracks(static fn(): Result => Result::commandFailure('The index does not hold the track.'));

        $states = [];
        foreach ([1, 2] as $time) {
            $states[$time] = $tracks->lookup(8, $this->video, 2, 4, SubtitleFormat::Pgs)->state;
        }

        self::assertSame([1 => EmbeddedTextState::Pending, 2 => EmbeddedTextState::Pending], $states);

        self::assertCount(1, $this->launched);
        self::assertStringEndsWith('-image2', $this->launched[0]);
    }

    public function testAFailedReadSaysWhyUntilItIsTriedAgain(): void
    {
        $tracks = $this->tracks(static fn(): Result => self::fail('A track that failed is not read again at once.'));
        $key = EmbeddedTextKey::forFile(8, $this->video, 2);
        self::assertNotNull($key);
        self::assertTrue($this->store->recordFailure($key, 'The subtitles could not be read from the video.')->isSuccess());

        $lookup = $tracks->lookup(8, $this->video, 2, 4, SubtitleFormat::Pgs);

        self::assertSame([EmbeddedTextState::Failed, 'The subtitles could not be read from the video.'], [$lookup->state, $lookup->reason]);
        self::assertSame(EmbeddedTextState::Failed, $tracks->lookup(8, $this->video . '.gone', 2, 4, SubtitleFormat::Pgs)->state);
    }

    /** @return Result<CueImageMap> */
    private function copyInto(string $directory): Result
    {
        $file = $directory . '/images.sup';
        file_put_contents($file, PictureTrackBytes::pgs([[1000, 2000, PictureTrackBytes::lines([4])], [3000, 4000, PictureTrackBytes::lines([5, 2])]]));

        return $this->images->map($file);
    }

    /** @param \Closure(string): Result<mixed> $byIndex */
    private function tracks(\Closure $byIndex): ImageTracks
    {
        $logger = self::createStub(LoggerInterface::class);
        $copier = self::createStub(ImageTrackCopier::class);
        $copier->method('copyByIndex')->willReturnCallback(static fn(string $video, int $id, SubtitleFormat $format, string $directory): Result => $byIndex($directory));
        $launcher = self::createStub(EmbeddedTextExtractionLauncher::class);
        $launcher->method('launch')->willReturnCallback(function (EmbeddedTextKey $key): Result {
            $this->launched[] = $key->directoryName();

            return Result::success();
        });

        return new ImageTracks($this->store, $launcher, new EmbeddedTextCachePruner($this->store), $copier, $this->images, new ResultHandler($logger), $logger);
    }
}
