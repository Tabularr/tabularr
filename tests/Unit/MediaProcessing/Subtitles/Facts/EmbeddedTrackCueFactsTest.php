<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DisplayUtils;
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
use App\MediaProcessing\Subtitles\Facts\SubtitleContentCheck;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsReader;
use App\MediaProcessing\Subtitles\Facts\SubtitleFactsRules;
use App\MediaProcessing\Subtitles\Facts\SubtitleFixChecks;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Subtitles\DialogueInLanguages;
use Tests\Support\Subtitles\EmbeddedTextCueReaderFactory;
use Tests\Support\Subtitles\FixPreviewFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Subtitles\TextLanguageDetectorFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Where the cues of a track inside a video start and stop, read from the embedded text cache:
 * at once when the video was extracted before, a wait while it is not, and a failure for a
 * track the extraction could not read, so the page measures that one from MediaInfo. A text
 * track's text is read as a subtitle file's is, so the cleaner and the checks of its text run
 * on it, and an image track says why they cannot.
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
        self::assertSame([2, 2_400_000, 5_712_000, 0, ''], [$facts->cueCount, $facts->firstStartMs, $facts->lastEndMs, $facts->cleanRemovals, $facts->cleanNote]);
    }

    /**
     * The cleaner and the checks of the text run on a text track as on a subtitle file, so an ad
     * inside a track is found, and an image track, which holds no text, says why they cannot run.
     */
    public function testTheCleanerRunsOnATextTrackAndAnImageTrackSaysWhyItCannot(): void
    {
        $this->extract([2 => "1\n00:00:10,000 --> 00:00:11,000\nwww.opensubtitles.org\n\n2\n00:05:00,000 --> 00:05:02,500\nA normal dialogue line.\n"], timing: 3);

        $reads = $this->reader()->read(9, $this->video, [2 => null, 3 => null], self::NOTE);

        self::assertSame(1, $reads[2]->facts?->cleanRemovals);
        self::assertNotNull($reads[2]->facts->finding(SubtitleContentCheck::Ads));
        $image = $reads[3]->facts;
        self::assertNotNull($image);
        self::assertNull($image->cleanRemovals);
        self::assertSame(self::NOTE, $image->cleanNote);
    }

    /** A caller that may not start a read of the video gets a wait for a video not extracted yet, and nothing starts. */
    public function testAReadThatMayNotStartAnExtractionStartsNone(): void
    {
        $launched = 0;
        $reads = $this->reader($launched)->read(9, $this->video, [2 => null], self::NOTE, startsExtraction: false);

        self::assertTrue($reads[2]->pending);
        self::assertSame(0, $launched);
        self::assertFalse(is_dir($this->cache), 'Nothing was written to the cache.');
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

    private function reader(int &$launched = 0): EmbeddedTrackCueFacts
    {
        $logger = self::createStub(LoggerInterface::class);
        $launcher = self::createStub(EmbeddedTextExtractionLauncher::class);
        $launcher->method('launch')->willReturnCallback(static function () use (&$launched): Result {
            $launched++;

            return Result::success('Queued.');
        });
        $cache = new EmbeddedTextCache(new EmbeddedTextStore($this->cache), $launcher, new ResultHandler($logger), $logger);
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
        [$preview] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));
        $facts = new SubtitleContentFactsReader(CueListLoaderFactory::real(), $preview, TextLanguageDetectorFactory::real(), new SubtitleFixChecks((new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview), new SubtitleFactsRules($config));

        return new EmbeddedTrackCueFacts($cache, EmbeddedTextCueReaderFactory::real(), $logger, $facts);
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
