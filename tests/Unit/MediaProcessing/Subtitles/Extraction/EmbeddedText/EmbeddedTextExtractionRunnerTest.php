<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\ResultHandler;
use App\Library\Contracts\LibraryScanActivity;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCachePruner;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionQueue;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionQueueRunner;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionRunner;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractor;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\ImageTrackCopier;
use App\MediaProcessing\Subtitles\Ocr\CueImageMap;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRepository;
use App\Realtime\Mercure\Events\EmbeddedTextExtractedEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see EmbeddedTextExtractionRunner} over a real store, with the extraction replaced
 * by a callback that writes track files and the hub replaced by a recording publisher.
 */
final class EmbeddedTextExtractionRunnerTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private EmbeddedTextStore $store;
    private string $video;
    private EmbeddedTextKey $key;

    /** @var list<array{topic: string, payload: array<string, mixed>}> */
    private array $published = [];

    private int $extractions = 0;

    /** @var list<int> the videos whose kept comparisons a run took away */
    private array $comparedAgain = [];

    /** @var \Closure(string, string): Result<list<EmbeddedTextTrack>> */
    private \Closure $extract;

    protected function setUp(): void
    {
        $this->store = new EmbeddedTextStore($this->createTemporaryDirectory('etrunner'));
        $this->video = $this->createTemporaryFile('etvideo', 'Movie.mkv');
        file_put_contents($this->video, 'video bytes');
        $key = EmbeddedTextKey::forFile(8, $this->video);
        self::assertNotNull($key);
        $this->key = $key;
        self::assertSucceeded($this->store->writeRequest($this->key, $this->video));

        $this->extract = static function (string $video, string $dir): Result {
            file_put_contents($dir . '/t2.srt', "1\n00:00:01,000 --> 00:00:02,000\nHi\n");

            return Result::successWithArray([new EmbeddedTextTrack(2, '9', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't2.srt', 'srt')]);
        };
    }

    public function testASuccessfulRunWritesTheManifestAndPublishesReady(): void
    {
        $exit = $this->runner()->run($this->key->directoryName());

        self::assertSame(EmbeddedTextExtractionRunner::EXIT_OK, $exit);
        $manifest = $this->store->readManifest($this->key, $jsonProblem);
        self::assertNotNull($manifest);
        self::assertSame('t2.srt', $manifest->tracks[0]->fileName);
        self::assertCount(1, $this->published);
        self::assertSame('/subtitles/embedded/8', $this->published[0]['topic']);
        self::assertEquals(EmbeddedTextExtractedEvent::ready(8, $this->key->directoryName())->toArray(), $this->published[0]['payload']);
        self::assertFalse($this->store->isExtractionRunning($this->key), 'The lock is released.');
    }

    /** An entry of an image-based track gets that track's copy and map, and the text of no track is read for it. */
    public function testAnEntryOfAnImageTrackGetsTheMapOfItsImages(): void
    {
        $key = new EmbeddedTextKey($this->key->mediaFileId, $this->key->size, $this->key->mtime, 3);
        $request = $this->store->readRequest($this->key, $jsonProblem);
        self::assertNotNull($request);
        self::assertSucceeded($this->store->writeRequest($key, $request['video_path']));
        $map = new CueImageMap('images.sup', 40, 0, [['start' => 1000, 'end' => 2000, 'width' => 30, 'height' => 20, 'from' => 0, 'to' => 90, 'own' => true, 'lines' => []]]);
        $copier = $this->createMock(ImageTrackCopier::class);
        $copier->expects(self::once())->method('copy')->with($request['video_path'], 3, $this->store->entryDirectory($key))->willReturn(Result::successWithObject($map));

        self::assertSame(EmbeddedTextExtractionRunner::EXIT_OK, $this->runner($copier)->run($key->directoryName()));

        self::assertEquals($map, $this->store->readImages($key));
        self::assertSame(0, $this->extractions);
        self::assertSame(EmbeddedTextExtractedEvent::ready(8, $key->directoryName())->toArray(), $this->published[0]['payload']);
    }

    public function testANameThatIsNotAnEntryIsAUsageError(): void
    {
        self::assertSame(EmbeddedTextExtractionRunner::EXIT_USAGE, $this->runner()->run('../etc'));
        self::assertSame(0, $this->extractions);
    }

    public function testAnotherHolderOfTheLockMeansThereIsNothingToDo(): void
    {
        $lock = $this->store->tryLock($this->key);
        self::assertNotNull($lock);

        $exit = $this->runner()->run($this->key->directoryName());
        $this->store->unlock($lock);

        self::assertSame(EmbeddedTextExtractionRunner::EXIT_OK, $exit);
        self::assertSame(0, $this->extractions);
        self::assertSame([], $this->published);
    }

    public function testAFinishedEntryIsNotExtractedAgain(): void
    {
        self::assertSucceeded($this->store->writeManifest(EmbeddedTextManifest::fromExtraction($this->key, [], 1)));

        self::assertSame(EmbeddedTextExtractionRunner::EXIT_OK, $this->runner()->run($this->key->directoryName()));
        self::assertSame(0, $this->extractions);
    }

    public function testAnEntryWithoutARequestFails(): void
    {
        $key = new EmbeddedTextKey(9, 1, 2);

        self::assertSame(EmbeddedTextExtractionRunner::EXIT_FAILED, $this->runner()->run($key->directoryName()));
        self::assertSame('The subtitle extraction was started without a video.', $this->store->readFailure($key, $jsonProblem)['reason'] ?? null);
    }

    public function testAVideoChangedBeforeTheRunFailsWithoutReadingIt(): void
    {
        file_put_contents($this->video, 'a different video');

        self::assertSame(EmbeddedTextExtractionRunner::EXIT_FAILED, $this->runner()->run($this->key->directoryName()));
        self::assertSame(0, $this->extractions);
        self::assertSame('The video changed before its subtitles were read.', $this->store->readFailure($this->key, $jsonProblem)['reason'] ?? null);
    }

    public function testAVanishedQueuedSourceDoesNotStrandTheNextVideo(): void
    {
        $queue = new EmbeddedTextExtractionQueue($this->store);
        $queue->enqueue($this->key)->getValue();
        $otherPath = $this->createTemporaryFile('etnext', 'Next.mkv');
        file_put_contents($otherPath, 'next video');
        $other = EmbeddedTextKey::forFile(9, $otherPath);
        if ($other === null) {
            self::fail('The next fixture video cannot be read.');
        }
        self::assertSucceeded($this->store->writeRequest($other, $otherPath));
        $queue->enqueue($other)->getValue();
        touch($this->store->root() . '/.queued-' . $this->key->directoryName(), 100);
        touch($this->store->root() . '/.queued-' . $other->directoryName(), 200);
        unlink($this->video);
        clearstatcache();

        $exit = (new EmbeddedTextExtractionQueueRunner($queue, $this->runner(), self::scans(false), new ResultHandler(self::createStub(LoggerInterface::class))))->run(0);

        self::assertSame(
            [0, 'The video cannot be read.', ['failed', 'ready'], 1, 't2.srt'],
            [$exit, $this->store->readFailure($this->key, $jsonProblem)['reason'] ?? null,
                array_column(array_column($this->published, 'payload'), 'state'), $this->extractions,
                $this->store->readManifest($other, $jsonProblem)?->tracks[0]->fileName],
        );
    }

    /**
     * During a library scan the worker reads the video a person waits on and leaves the one Read
     * New Subtitles asked for queued, and a worker after the scan reads it.
     */
    public function testAWorkerLeavesTheBackgroundRequestQueuedWhileAScanRuns(): void
    {
        $queue = new EmbeddedTextExtractionQueue($this->store);
        $queue->enqueue($this->key, true)->getValue();
        $personPath = $this->createTemporaryFile('etperson', 'Person.mkv');
        file_put_contents($personPath, 'the video a person opened');
        $person = EmbeddedTextKey::forFile(9, $personPath);
        if ($person === null) {
            self::fail('The fixture video a person opened cannot be read.');
        }
        self::assertSucceeded($this->store->writeRequest($person, $personPath));
        $queue->enqueue($person)->getValue();

        $during = (new EmbeddedTextExtractionQueueRunner($queue, $this->runner(), self::scans(true), new ResultHandler(self::createStub(LoggerInterface::class))))->run(0);

        self::assertSame(
            [0, 1, true, false],
            [$during, $this->extractions, $this->store->readManifest($person, $jsonProblem) !== null, $this->store->readManifest($this->key, $jsonProblem) !== null],
            'Only the video a person waits on is read during the scan.',
        );

        $after = (new EmbeddedTextExtractionQueueRunner($queue, $this->runner(), self::scans(false), new ResultHandler(self::createStub(LoggerInterface::class))))->run(0);

        self::assertSame([0, 2, true], [$after, $this->extractions, $this->store->readManifest($this->key, $jsonProblem) !== null]);
    }

    public function testAVideoChangedDuringTheRunLeavesNoManifestAndNoTrackFiles(): void
    {
        $inner = $this->extract;
        $this->extract = function (string $video, string $dir) use ($inner): Result {
            $result = $inner($video, $dir);
            file_put_contents($this->video, 'replaced while it was read');

            return $result;
        };

        $exit = $this->runner()->run($this->key->directoryName());

        self::assertSame(EmbeddedTextExtractionRunner::EXIT_FAILED, $exit);
        self::assertNull($this->store->readManifest($this->key, $jsonProblem));
        self::assertFileDoesNotExist($this->store->entryDirectory($this->key) . '/t2.srt');
        self::assertSame('failed', $this->published[0]['payload']['state'] ?? null);
        self::assertSame('The video changed while its subtitles were read.', $this->published[0]['payload']['reason'] ?? null);
    }

    public function testAFailedExtractionIsRecordedAndPublished(): void
    {
        $this->extract = static fn(): Result => Result::commandFailure('mkvextract failed');

        self::assertSame(EmbeddedTextExtractionRunner::EXIT_FAILED, $this->runner()->run($this->key->directoryName()));
        self::assertSame('The subtitles could not be read from the video.', $this->store->readFailure($this->key, $jsonProblem)['reason'] ?? null);
        self::assertSame('failed', $this->published[0]['payload']['state'] ?? null);
    }

    /**
     * A failure counts against the video only when the video is still there as it was and the tool
     * ran, and the next extraction counts on from the record of the last one.
     */
    public function testOnlyAVideoThatWasReadAndGaveNoSubtitlesCountsAsAFailedAttempt(): void
    {
        $attempts = fn(): ?int => $this->store->readFailure($this->key, $problem)['attempts'] ?? null;
        $this->extract = static fn(): Result => Result::commandFailure('mkvextract failed');
        $this->runner()->run($this->key->directoryName());
        self::assertSame(1, $attempts());
        $this->runner()->run($this->key->directoryName());
        self::assertSame(2, $attempts());

        $this->extract = static fn(): Result => Result::commandFailure('mkvextract is not installed')->withFailureReason(ExternalTool::MkvExtract);
        $this->runner()->run($this->key->directoryName());
        self::assertSame(0, $attempts(), 'A tool that is not installed says nothing about the video.');

        $this->extract = static function (string $video): Result {
            unlink($video);
            clearstatcache();

            return Result::commandFailure('mkvextract failed');
        };
        $this->runner()->run($this->key->directoryName());
        self::assertSame(0, $attempts(), 'A drive that went away says nothing about the video.');
        self::assertSame('The video cannot be read.', $this->store->readFailure($this->key, $problem)['reason'] ?? null);
    }

    /** New Subtitles settles the rows of a video no extraction could read, so one that can reads them anew. */
    public function testASuccessAfterAFailedAttemptHasTheRowsOfTheVideoComparedAgain(): void
    {
        $this->runner()->run($this->key->directoryName());
        self::assertSame([], $this->comparedAgain);

        $this->store->delete($this->key);
        self::assertSucceeded($this->store->writeRequest($this->key, $this->video));
        self::assertSucceeded($this->store->recordFailure($this->key, 'The subtitles could not be read from the video.', 2));
        $this->runner()->run($this->key->directoryName());
        self::assertSame([8], $this->comparedAgain);
    }

    public function testASuccessfulRunClearsAnEarlierFailure(): void
    {
        self::assertSucceeded($this->store->recordFailure($this->key, 'old failure'));

        $this->runner()->run($this->key->directoryName());

        self::assertNull($this->store->readFailure($this->key, $jsonProblem));
    }

    public function testASuccessfulRunPrunesAnOlderEntryOfTheSameVideo(): void
    {
        $older = new EmbeddedTextKey(8, 5, 5);
        self::assertSucceeded($this->store->writeManifest(EmbeddedTextManifest::fromExtraction($older, [], 1)));

        $this->runner()->run($this->key->directoryName());

        self::assertNull($this->store->readManifest($older, $jsonProblem));
    }

    private static function scans(bool $running): LibraryScanActivity
    {
        return new readonly class ($running) implements LibraryScanActivity {
            public function __construct(private bool $running) {}

            #[\Override]
            public function any(): Result
            {
                return Result::successWithBool($this->running);
            }
        };
    }

    private function runner(?ImageTrackCopier $imageTracks = null): EmbeddedTextExtractionRunner
    {
        $logger = self::createStub(LoggerInterface::class);

        $extractor = self::createStub(EmbeddedTextExtractor::class);
        $extractor->method('extract')->willReturnCallback(function (string $video, string $dir): Result {
            $this->extractions++;

            return ($this->extract)($video, $dir);
        });

        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, MercureEvent $event): Result {
            $this->published[] = ['topic' => $topic, 'payload' => $event->toArray()];

            return Result::success();
        });

        $comparisons = self::createStub(SubtitleComparisonRepository::class);
        $comparisons->method('deleteOfVideo')->willReturnCallback(function (int $videoId): Result {
            $this->comparedAgain[] = $videoId;

            return Result::successWithInt(1);
        });

        return new EmbeddedTextExtractionRunner(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->store,
            $extractor,
            new EmbeddedTextCachePruner($this->store),
            $publisher,
            new ResultHandler($logger),
            $logger,
            self::createStub(\App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisService::class),
            $comparisons,
            $imageTracks ?? self::createStub(ImageTrackCopier::class),
        );
    }
}
