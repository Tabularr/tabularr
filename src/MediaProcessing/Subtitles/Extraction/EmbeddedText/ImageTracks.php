<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Ocr\CueImages;

/**
 * Gives the images of the cues of an image-based track, from a copy of the track that the embedded text
 * cache keeps for as long as someone reads it. No image is kept, because each is drawn in a few
 * milliseconds.
 *
 * A track the index of an MKV holds is copied at once. Any other track means a read of the whole video, so
 * the answer is pending, the worker that extracts subtitle text copies the track, and its end is published
 * on {@see \App\Realtime\Mercure\MercureTopics::embeddedText()}, as the end of an extraction of text is.
 *
 * @phpstan-import-type CueImage from CueImages
 */
final class ImageTracks
{
    public function __construct(
        private readonly EmbeddedTextStore $store,
        private readonly EmbeddedTextExtractionLauncher $launcher,
        private readonly EmbeddedTextCachePruner $pruner,
        private readonly ImageTrackCopier $copier,
        private readonly CueImages $images,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Where the copy of a track stands, starting one when there is none.
     *
     * @param int $ordinal The track's place among the video's subtitle tracks, counted from 0.
     * @param int|null $id The number mkvmerge gives the track, for a track of an MKV.
     */
    public function lookup(int $mediaFileId, string $videoPath, int $ordinal, ?int $id, SubtitleFormat $format): ImageTrackLookup
    {
        $key = EmbeddedTextKey::forFile($mediaFileId, $videoPath, $ordinal);
        if ($key === null) {
            return new ImageTrackLookup(EmbeddedTextState::Failed, reason: 'The video cannot be read.');
        }
        $ready = $this->ready($key);
        if ($ready !== null) {
            return $ready;
        }
        if ($this->store->isExtractionRunning($key)) {
            return new ImageTrackLookup(EmbeddedTextState::Pending);
        }
        $now = time();
        $failure = $this->store->readFailure($key, $problem);
        if ($failure !== null && $now - $failure['failed_at'] < SettingsRegistry::EMBEDDED_TEXT_FAILURE_RETRY_SECONDS) {
            return new ImageTrackLookup(EmbeddedTextState::Failed, reason: $failure['reason']);
        }
        $request = $this->store->readRequest($key, $problem);
        if ($request !== null && $now - $request['requested_at'] < SettingsRegistry::EMBEDDED_TEXT_START_GRACE_SECONDS) {
            return new ImageTrackLookup(EmbeddedTextState::Pending);
        }

        return ($id === null ? null : $this->copyNow($key, $videoPath, $id, $format)) ?? $this->start($key, $videoPath);
    }

    /**
     * The images of these cues of a track that was copied, by their number counted from 0, or null when no
     * copy of the track of the video as it is now is kept.
     *
     * @param list<int> $numbers
     * @return Result<array<int, CueImage>>|null
     */
    public function draw(int $mediaFileId, string $videoPath, int $ordinal, array $numbers): ?Result
    {
        $key = EmbeddedTextKey::forFile($mediaFileId, $videoPath, $ordinal);
        $ready = $key === null ? null : $this->ready($key);

        return $ready?->map === null ? null : $this->images->draw($ready->path, $ready->map, $numbers);
    }

    private function ready(EmbeddedTextKey $key): ?ImageTrackLookup
    {
        $map = $this->store->readImages($key);
        if ($map === null) {
            return null;
        }
        $this->store->markUsed($key);

        return new ImageTrackLookup(EmbeddedTextState::Ready, $map, $this->store->entryDirectory($key) . DIRECTORY_SEPARATOR . $map->file);
    }

    /** The copy the index of the video gives, or null when the whole video has to be read. */
    private function copyNow(EmbeddedTextKey $key, string $videoPath, int $id, SubtitleFormat $format): ?ImageTrackLookup
    {
        $lock = $this->store->tryLock($key);
        if ($lock === null) {
            return new ImageTrackLookup(EmbeddedTextState::Pending);
        }
        try {
            $map = $this->copier->copyByIndex($videoPath, $id, $format, $this->store->entryDirectory($key))->log($this->resultHandler, __METHOD__);
            if ($map->isFailure() || $this->store->writeImages($key, $map->getValue())->log($this->resultHandler, __METHOD__)->isFailure()) {
                $this->store->clearExtractedFiles($key);

                return null;
            }
        } finally {
            $this->store->unlock($lock);
        }
        $this->pruner->prune($key)->log($this->resultHandler, __METHOD__);

        return $this->ready($key);
    }

    private function start(EmbeddedTextKey $key, string $videoPath): ImageTrackLookup
    {
        $this->logger->debug('The images of ' . LogText::name($key->directoryName()) . ' wait for a read of the whole video.', LogCategory::forClass(self::class));
        $started = $this->store->writeRequest($key, $videoPath)->log($this->resultHandler, __METHOD__);
        if ($started->isSuccess()) {
            $started = $this->launcher->launch($key)->log($this->resultHandler, __METHOD__);
        }
        if ($started->isFailure()) {
            $reason = 'The images could not be read out of the video.';
            $this->store->recordFailure($key, $reason)->log($this->resultHandler, __METHOD__);

            return new ImageTrackLookup(EmbeddedTextState::Failed, reason: $reason);
        }

        return new ImageTrackLookup(EmbeddedTextState::Pending);
    }
}
