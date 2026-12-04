<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Facts\EmbeddedTrackCueFacts;
use App\MediaProcessing\Subtitles\Facts\EmbeddedTrackCueRead;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\DialogueInLanguages;
use Tests\Support\Subtitles\EmbeddedTextCueReaderFactory;
use Tests\Support\Subtitles\TextLanguageDetectorFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Where the cues of a track inside a video start and stop, read from the embedded text cache:
 * at once when the video was extracted before, a wait while it is not, and a failure for a
 * track the extraction could not read, so the page measures that one from MediaInfo.
 */
final class EmbeddedTrackCueFactsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOTE = 'The cleaner does not look at a track.';

    private string $cache = '';
    private string $video = '';

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('track-cue-facts');
        $this->cache = $root . '/cache';
        $this->video = $root . '/Movie (2020).mkv';
        file_put_contents($this->video, 'video bytes');
    }

    public function testAnExtractedTrackAnswersWhereItsCuesStartAndStop(): void
    {
        $this->extract([2 => "1\n00:40:00,000 --> 00:40:02,500\nThe weir held.\n\n2\n01:35:10,000 --> 01:35:12,000\nThen we open it.\n"]);

        $reads = $this->reader()->read(9, $this->video, [2 => null], self::NOTE);

        $facts = $reads[2]->facts;
        self::assertNotNull($facts);
        self::assertSame([2, 2_400_000, 5_712_000, null, self::NOTE], [$facts->cueCount, $facts->firstStartMs, $facts->lastEndMs, $facts->cleanRemovals, $facts->cleanNote]);
    }

    /**
     * A text track keeps the language its cues read as, which the page compares with the track's
     * tag, and an image track keeps none, because its cues hold no text.
     */
    public function testATextTrackKeepsTheLanguageItReadsAsAndAnImageTrackNone(): void
    {
        $this->extract([2 => DialogueInLanguages::srt(DialogueInLanguages::FRENCH)], timing: 3);

        $reads = $this->reader()->read(9, $this->video, [2 => null, 3 => null], self::NOTE);

        $french = $reads[2]->facts?->language;
        self::assertNotNull($french);
        self::assertSame('FR', $french->language);
        self::assertTrue($french->isReliable());
        self::assertNotNull($reads[3]->facts);
        self::assertSame(2, $reads[3]->facts->cueCount);
        self::assertNull($reads[3]->facts->language);
    }

    /** A video not extracted yet starts its extraction and answers a wait for each track asked about. */
    public function testAVideoNotExtractedYetAnswersAWait(): void
    {
        $reads = $this->reader()->read(9, $this->video, [2 => null, 3 => 'uid-3'], self::NOTE);

        self::assertSame([2, 3], array_keys($reads));
        self::assertTrue($reads[2]->pending);
        self::assertTrue($reads[3]->pending);
    }

    /** A track the extraction holds no cues for, or does not hold, is measured from MediaInfo instead. */
    public function testATrackWithNoReadableCuesFails(): void
    {
        $this->extract([2 => "1\n00:00:01,000 --> 00:00:02,000\nHello.\n"], unsupported: 4);

        $reads = $this->reader()->read(9, $this->video, [4 => null, 5 => null], self::NOTE);

        self::assertTrue($reads[4]->failedToRead());
        self::assertTrue($reads[5]->failedToRead());
    }

    /** A video that is gone cannot be read, so each track fails rather than waiting forever. */
    public function testAVideoThatIsGoneFails(): void
    {
        unlink($this->video);

        $reads = $this->reader()->read(9, $this->video, [2 => null], self::NOTE);

        self::assertEquals([2 => EmbeddedTrackCueRead::failed()], $reads);
    }

    private function reader(): EmbeddedTrackCueFacts
    {
        $logger = self::createStub(LoggerInterface::class);
        $launcher = self::createStub(EmbeddedTextExtractionLauncher::class);
        $launcher->method('launch')->willReturn(Result::success('Queued.'));
        $cache = new EmbeddedTextCache(new EmbeddedTextStore($this->cache), $launcher, new ResultHandler($logger), $logger);

        return new EmbeddedTrackCueFacts($cache, EmbeddedTextCueReaderFactory::real(), $logger, TextLanguageDetectorFactory::real());
    }

    /**
     * Writes a finished extraction of the video, one SRT track for each text given by its
     * stream order, an image track with two images at the timing order given, and an unsupported
     * track at the order given.
     *
     * @param array<int, string> $texts
     */
    private function extract(array $texts, ?int $unsupported = null, ?int $timing = null): void
    {
        $store = new EmbeddedTextStore($this->cache);
        $key = EmbeddedTextKey::forFile(9, $this->video);
        self::assertNotNull($key);
        self::assertTrue($store->ensureEntryDirectory($key));
        $tracks = [];
        foreach ($texts as $order => $text) {
            $track = new EmbeddedTextTrack($order, null, 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't' . $order . '.srt', 'srt');
            file_put_contents($store->trackPath($key, $track), $text);
            $tracks[] = $track;
        }
        if ($timing !== null) {
            $track = new EmbeddedTextTrack($timing, null, 'S_HDMV/PGS', EmbeddedTextTrackKind::Timing, 't' . $timing . '.timing.json', 'sup');
            file_put_contents($store->trackPath($key, $track), '[[1000,2500],[4000,6000]]');
            $tracks[] = $track;
        }
        if ($unsupported !== null) {
            $tracks[] = new EmbeddedTextTrack($unsupported, null, 'S_DVBSUB', EmbeddedTextTrackKind::Unsupported);
        }
        self::assertTrue($store->writeManifest(EmbeddedTextManifest::fromExtraction($key, $tracks, 1))->isSuccess());
    }
}
