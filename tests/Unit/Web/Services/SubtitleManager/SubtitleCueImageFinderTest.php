<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCachePruner;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\ImageTrackCopier;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\ImageTracks;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Ocr\CueImages;
use App\MediaProcessing\Subtitles\Ocr\DvbSubReader;
use App\MediaProcessing\Subtitles\Ocr\OcrReading;
use App\MediaProcessing\Subtitles\Ocr\OcrReadingStore;
use App\MediaProcessing\Subtitles\Ocr\PgsReader;
use App\MediaProcessing\Subtitles\Ocr\VobSubReader;
use App\Web\Services\SubtitleManager\SubtitleCueImageFinder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitlePreview;
use Tests\Support\Subtitles\PictureTrackBytes;

/**
 * Mirrors: src/Web/Services/SubtitleManager/SubtitleCueImageFinder.php
 *
 * A subtitle gets the images of the track it was read from, and never those of another track, and a
 * subtitle without images says why in one line.
 */
final class SubtitleCueImageFinderTest extends TestCase
{
    use BuildsSubtitlePreview;

    /** @var array<int, string> the bytes of each image-based track by the number mkvmerge gives it */
    private array $tracks = [];
    private ?OcrReading $reading = null;
    private int $shift = 0;

    protected function setUp(): void
    {
        $this->buildLibrary();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testTheKeptReadingNamesTheTrackAmongTwoThatStartTheirCuesTogether(): void
    {
        $this->tracks = [3 => self::pgs([4, 5]), 4 => self::pgs([6, 7])];
        $this->reading = $this->readingOf(4);

        $found = $this->find([self::image(3, 'en'), self::image(4, 'en')]);

        self::assertSame(['ready', 1], [$found['state'], $found['track']]);
        self::assertSame([[1000, 2000], [3000, 4000]], array_map(static fn(array $cue): array => [$cue[0], $cue[1]], $found['cues']));
        self::assertSame(12, $found['letter']);
        self::assertSame([1, 13, 1, 33, 13], $found['cues'][0][4][0]);
    }

    public function testWithoutAReadingTheTrackOfItsLanguageThatStartsWithItsCuesIsItsOwn(): void
    {
        $this->tracks = [3 => self::pgs([4, 5]), 4 => self::pgs([4, 5], 50_000), 5 => self::pgs([6, 7])];

        $found = $this->find([self::image(3, 'fr'), self::image(4, 'en'), self::image(5, 'en')]);

        self::assertSame(['ready', 2], [$found['state'], $found['track']]);
    }

    public function testATrackInsideAVideoGetsItsImagesOnTheClockTheVideoPlaysOn(): void
    {
        $this->tracks = [3 => self::pgs([4, 5], 61_000)];
        $this->shift = 60_000;

        $found = $this->find([self::image(3, 'en')], embedded: true);

        self::assertSame('ready', $found['state']);
        self::assertSame([1000, 3000], array_column($found['cues'], 0));
    }

    public function testASubtitleWithNoImagesSaysWhyInOneLine(): void
    {
        self::assertSame(['none', SubtitleCueImageFinder::NOT_FROM_IMAGES], $this->reason([]));

        $this->tracks = [3 => self::pgs([4, 5], 50_000)];
        self::assertSame(['none', SubtitleCueImageFinder::NOT_FROM_IMAGES], $this->reason([self::image(3, 'en')]));

        $this->reading = new OcrReading('of a track that was removed', 'eng', []);
        self::assertSame(['none', SubtitleCueImageFinder::TRACK_GONE], $this->reason([self::image(3, 'en')]));

        self::assertTrue(unlink($this->video));
        self::assertSame(['none', SubtitleCueImageFinder::VIDEO_GONE], $this->reason([self::image(3, 'en')]));
    }

    public function testATrackTheIndexDoesNotHoldIsWaitedFor(): void
    {
        self::assertSame(['pending', ''], $this->reason([self::image(3, 'en')]));
    }

    /**
     * @param list<SubtitleSource> $tracks
     * @return array{0: string, 1: string}
     */
    private function reason(array $tracks): array
    {
        $found = $this->find($tracks);

        return [$found['state'], $found['reason']];
    }

    /**
     * @param list<SubtitleSource> $tracks
     * @return array{state: string, reason: string, track: int, letter: int, cues: list<array{0: int, 1: int, 2: int, 3: int, 4: list<list<int>>}>}
     */
    private function find(array $tracks, bool $embedded = false): array
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $images = new CueImages(new PgsReader(), new VobSubReader(), new DvbSubReader());
        $copier = self::createStub(ImageTrackCopier::class);
        $copier->method('copyByIndex')->willReturnCallback(function (string $video, int $id, SubtitleFormat $format, string $directory) use ($images): Result {
            if (!isset($this->tracks[$id])) {
                return Result::commandFailure('The index does not hold the track.');
            }
            file_put_contents($directory . '/images.sup', $this->tracks[$id]);

            return $images->map($directory . '/images.sup');
        });
        $launcher = self::createStub(EmbeddedTextExtractionLauncher::class);
        $launcher->method('launch')->willReturn(Result::success());
        $readings = self::createStub(OcrReadingStore::class);
        $readings->method('find')->willReturnCallback(fn(): Result => Result::successWithNullableObject($this->reading, OcrReading::class));
        $text = self::createStub(SubtitleTrackText::class);
        $text->method('shiftMs')->willReturnCallback(fn(): int => $this->shift);
        $store = new EmbeddedTextStore($this->createTemporaryDirectory('cue-image-finder'));
        $finder = new SubtitleCueImageFinder(new ImageTracks($store, $launcher, new EmbeddedTextCachePruner($store), $copier, $images, $handler, $logger), $readings, $this->playableFileLocator(), $text, $handler);
        $own = new SubtitleSource($embedded ? SubtitleOrigin::Embedded : SubtitleOrigin::External, $this->videoId, $this->video, '', '', null, 9, '', 'en', 'en', false, false, false, false, SubtitleFormat::Srt, '', null, null, null, null);

        return $finder->find(new VideoSubtitles($this->videoId, $this->video, 'Show', [], '', null, new SourceFingerprint(1, 1), [...$tracks, $own]), $own, [['start' => 1000, 'text' => 'One'], ['start' => 3000, 'text' => 'Two']]);
    }

    private function readingOf(int $track): OcrReading
    {
        $cues = (new PgsReader())->read($this->tracks[$track]);
        self::assertIsArray($cues);

        return new OcrReading(OcrReading::trackKeyOf($cues, 'eng'), 'eng', []);
    }

    /** @param array{0: int, 1: int} $strokes How many letters each of the two cues has. */
    private static function pgs(array $strokes, int $from = 1000): string
    {
        return PictureTrackBytes::pgs([[$from, $from + 1000, PictureTrackBytes::lines([$strokes[0]])], [$from + 2000, $from + 3000, PictureTrackBytes::lines([$strokes[1]])]]);
    }

    private static function image(int $order, string $language): SubtitleSource
    {
        return new SubtitleSource(SubtitleOrigin::Embedded, 1, '/tv/Show.mkv', '', '', null, $order, '', $language, $language, false, false, false, false, SubtitleFormat::Pgs, '', null, null, null, null);
    }
}
