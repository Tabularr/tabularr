<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Core\Files\PageReadEnd;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\ExternalTool;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisService;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRepository;
use App\MediaProcessing\Subtitles\Ocr\CueImageMap;
use App\Realtime\Mercure\Events\EmbeddedTextExtractedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * Runs one extraction for `bin/embedded-text-extract.php`: takes the entry's lock, reads the
 * video, writes the manifest, publishes the outcome and prunes the cache. An entry of an image-based track
 * gets the copy of that track and the map of its images in place of the text of every track.
 *
 * The video is stat'ed before and after the read. A video that changed in between yields a
 * failure rather than a manifest, because the tracks would describe neither version, and
 * the next request, holding the new fingerprint, starts a fresh extraction.
 */
final class EmbeddedTextExtractionRunner
{
    public const int EXIT_OK = 0;
    public const int EXIT_FAILED = 1;
    public const int EXIT_USAGE = 2;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly EmbeddedTextStore       $store,
        private readonly EmbeddedTextExtractor   $extractor,
        private readonly EmbeddedTextCachePruner $pruner,
        private readonly MercurePublisher        $publisher,
        private readonly ResultHandler           $resultHandler,
        private readonly LoggerInterface         $logger,
        private readonly EmbeddedSubtitleAnalysisService $analysisResults,
        private readonly SubtitleComparisonRepository $comparisons,
        private readonly ImageTrackCopier        $imageTracks,
    ) {}

    /** Returns the process exit code. Another process holding the entry's lock is a success. */
    public function run(string $directoryName): int
    {
        $key = EmbeddedTextKey::fromDirectoryName($directoryName);
        if ($key === null) {
            $this->logger->error('Not an embedded text entry: ' . LogText::name($directoryName), LogCategory::forClass(self::class));

            return self::EXIT_USAGE;
        }

        $lock = $this->store->tryLock($key);
        if ($lock === null) {
            $this->logger->debug('Another process holds the lock for ' . LogText::name($directoryName), LogCategory::forClass(self::class));

            return self::EXIT_OK;
        }

        try {
            return $this->extractUnderLock($key);
        } finally {
            $this->store->unlock($lock);
        }
    }

    private function extractUnderLock(EmbeddedTextKey $key): int
    {
        $problem = null;
        $done = $key->imageTrack === null ? $this->store->readManifest($key, $problem) : $this->store->readImages($key);
        if ($problem !== null) {
            $this->logger->debug($problem, LogCategory::forClass(self::class));
        }
        if ($done !== null) {
            return self::EXIT_OK;
        }

        $request = $this->store->readRequest($key, $problem);
        if ($problem !== null) {
            $this->logger->debug($problem, LogCategory::forClass(self::class));
        }
        if ($request === null) {
            return $this->fail($key, 'The subtitle extraction was started without a video.');
        }

        // Read before the files of the entry are cleared, because the record is one of them.
        $attempts = $this->store->readFailure($key, $problem)['attempts'] ?? 0;
        if ($problem !== null) {
            $this->logger->debug($problem, LogCategory::forClass(self::class));
        }
        $this->store->clearExtractedFiles($key);
        $videoPath = $request['video_path'];
        $before = EmbeddedTextKey::forFile($key->mediaFileId, $videoPath);
        if ($before === null) {
            return $this->fail($key, 'The video cannot be read.');
        }
        if (!$before->isOfSameFile($key)) {
            return $this->fail($key, 'The video changed before its subtitles were read.');
        }

        $started = $this->monotonicClock->now();
        $extracted = ($key->imageTrack === null
            ? $this->extractor->extract($videoPath, $this->store->entryDirectory($key))
            : $this->imageTracks->copy($videoPath, $key->imageTrack, $this->store->entryDirectory($key)))->log($this->resultHandler, __METHOD__);
        if ($extracted->isFailure()) {
            if ($extracted->getFailureReason() === PageReadEnd::FileMoves) {
                return $this->fail($key, 'A task moved or replaced the video while Tabularr read its subtitles.');
            }
            $now = EmbeddedTextKey::forFile($key->mediaFileId, $videoPath);
            if ($now === null) {
                return $this->fail($key, 'The video cannot be read.');
            }

            // Only a video that is still there unchanged is at fault, and not one whose drive went
            // away while it was read or that a missing tool never read.
            return $this->fail($key, 'The subtitles could not be read from the video.', $now->isOfSameFile($key) && !$extracted->getFailureReason() instanceof ExternalTool ? $attempts + 1 : 0);
        }

        $after = EmbeddedTextKey::forFile($key->mediaFileId, $videoPath);
        if ($after === null || !$after->isOfSameFile($key)) {
            return $this->fail($key, 'The video changed while its subtitles were read.');
        }
        if ($key->imageTrack !== null) {
            /** @var CueImageMap $map */
            $map = $extracted->getValue();

            return $this->store->writeImages($key, $map)->log($this->resultHandler, __METHOD__)->isFailure()
                ? $this->fail($key, 'The subtitle cache cannot be written.')
                : $this->finish($key, 'the images of ' . CountFormatter::withNoun(count($map->cues), 'cue', 'cues'), $started);
        }

        /** @var list<EmbeddedTextTrack> $tracks */
        $tracks = $extracted->getValue();
        $manifestWrite = $this->store->writeManifest(EmbeddedTextManifest::fromExtraction($key, $tracks, time()))->log($this->resultHandler, __METHOD__);
        if ($manifestWrite->isFailure()) {
            return $this->fail($key, 'The subtitle cache cannot be written.');
        }

        $this->analysisResults->analyze(EmbeddedTextManifest::fromExtraction($key, $tracks, time()));
        if ($attempts > 0) {
            // A row of New Subtitles may have been settled without the tracks that could not be read.
            $this->comparisons->deleteOfVideo($key->mediaFileId)->log($this->resultHandler, __METHOD__);
        }


        return $this->finish($key, CountFormatter::withNoun(count($tracks), 'subtitle track', 'subtitle tracks'), $started);
    }

    /** Publishes that the entry is ready and prunes the cache around it. */
    private function finish(EmbeddedTextKey $key, string $what, float $started): int
    {
        $this->logger->verbose(sprintf(
            'Extracted %s of media_file_id=%d in %.1f s.',
            $what,
            $key->mediaFileId,
            $this->monotonicClock->now() - $started,
        ), LogCategory::forClass(self::class));

        $this->publisher->publishEvent(MercureTopics::embeddedText($key->mediaFileId), EmbeddedTextExtractedEvent::ready($key->mediaFileId, $key->directoryName()))
            ->log($this->resultHandler, __METHOD__);
        $this->pruner->prune($key)->log($this->resultHandler, __METHOD__);

        return self::EXIT_OK;
    }

    /**
     * Records the failure, drops any partial output and publishes the outcome.
     *
     * @param int $attempts how many extractions in a row got no subtitles from this version of the video
     */
    private function fail(EmbeddedTextKey $key, string $reason, int $attempts = 0): int
    {
        $this->logger->warning('Embedded text extraction failed for ' . LogText::name($key->directoryName()) . ': ' . $reason, LogCategory::forClass(self::class));
        $this->store->clearExtractedFiles($key);
        $this->store->recordFailure($key, $reason, $attempts)->log($this->resultHandler, __METHOD__);
        $this->publisher->publishEvent(MercureTopics::embeddedText($key->mediaFileId), EmbeddedTextExtractedEvent::failed($key->mediaFileId, $reason, $key->directoryName()))
            ->log($this->resultHandler, __METHOD__);

        return self::EXIT_FAILED;
    }
}
