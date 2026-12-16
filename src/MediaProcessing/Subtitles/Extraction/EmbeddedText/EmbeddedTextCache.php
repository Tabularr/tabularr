<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\ResultHandler;

/**
 * Answers a request for a video's embedded subtitle tracks without making it wait on a
 * demux.
 *
 * A finished extraction is served from disk. Otherwise the answer is pending and an
 * extraction runs in a detached worker, which publishes its end on
 * {@see \App\Realtime\Mercure\MercureTopics::embeddedText()}. A request that finds an
 * extraction running or just started joins it rather than starting another.
 *
 * An extraction started inside {@see self::inBackground()} is one nobody waits on, which a library
 * scan holds back, and every other is one a person waits on, which runs during a scan.
 */
final class EmbeddedTextCache
{
    /**
     * How many extractions in a row must read the same version of a video and get no subtitles from
     * it before the failure counts as one that will not change. One may fail for a passing reason,
     * such as a full disk, and the next runs at least
     * {@see SettingsRegistry::EMBEDDED_TEXT_FAILURE_RETRY_SECONDS} later.
     */
    public const int LASTING_ATTEMPTS = 2;

    /** Whether the extractions this cache starts now are background ones, set only for the length of {@see self::inBackground()}. */
    private bool $background = false;

    public function __construct(
        private readonly EmbeddedTextStore              $store,
        private readonly EmbeddedTextExtractionLauncher $launcher,
        private readonly ResultHandler                  $resultHandler,
        private readonly LoggerInterface                $logger,
    ) {}

    /**
     * Runs `$read` with every extraction it starts queued as a background one, which waits while a
     * library scan runs, for Read New Subtitles, whose reads nobody waits on. The cache is shared
     * by the whole process, so the flag holds only for the length of the call.
     *
     * @template T
     * @param \Closure(): T $read
     * @return T
     */
    public function inBackground(\Closure $read): mixed
    {
        $outer = $this->background;
        $this->background = true;
        try {
            return $read();
        } finally {
            $this->background = $outer;
        }
    }

    /**
     * Where the video's tracks stand, starting an extraction when none is ready or running.
     *
     * @param bool $retriesLasting whether a failure that will not change is tried again, which a
     *     person who opened the subtitle asks for, and a read in the background, which would read the
     *     whole video again and again for nothing, does not
     */
    public function lookup(int $mediaFileId, string $videoPath, bool $retriesLasting = true): EmbeddedTextLookup
    {
        $key = EmbeddedTextKey::forFile($mediaFileId, $videoPath);
        if ($key === null) {
            $this->logger->warning('Embedded text lookup cannot stat media_file_id=' . $mediaFileId . ' path=' . LogText::path($videoPath), LogCategory::forClass(self::class));

            return EmbeddedTextLookup::failed(null, 'The video cannot be read.');
        }

        $manifest = $this->store->readManifest($key, $problem);
        if ($problem !== null) {
            $this->logger->debug($problem, LogCategory::forClass(self::class));
        }
        if ($manifest !== null) {
            $this->store->markUsed($key);

            return EmbeddedTextLookup::ready($manifest);
        }

        if ($this->store->isExtractionRunning($key)) {
            return EmbeddedTextLookup::pending($key);
        }

        $now = time();
        $failure = $this->store->readFailure($key, $problem);
        if ($problem !== null) {
            $this->logger->debug($problem, LogCategory::forClass(self::class));
        }
        $lasting = $failure !== null && $failure['attempts'] >= self::LASTING_ATTEMPTS;
        if ($failure !== null && (($lasting && !$retriesLasting) || $now - $failure['failed_at'] < SettingsRegistry::EMBEDDED_TEXT_FAILURE_RETRY_SECONDS)) {
            return EmbeddedTextLookup::failed($key, $failure['reason'], $lasting);
        }

        $request = $this->store->readRequest($key, $problem);
        if ($problem !== null) {
            $this->logger->debug($problem, LogCategory::forClass(self::class));
        }
        if ($request !== null && $now - $request['requested_at'] < SettingsRegistry::EMBEDDED_TEXT_START_GRACE_SECONDS) {
            return EmbeddedTextLookup::pending($key);
        }

        return $this->start($key, $videoPath);
    }

    /**
     * The video's tracks when an extraction of the video as it is now has finished, or null.
     * It never starts an extraction, so a caller can ask about many videos at once.
     */
    public function ready(int $mediaFileId, string $videoPath): ?EmbeddedTextManifest
    {
        $key = EmbeddedTextKey::forFile($mediaFileId, $videoPath);

        if ($key === null) {
            return null;
        }
        $manifest = $this->store->readManifest($key, $problem);
        if ($problem !== null) {
            $this->logger->debug($problem, LogCategory::forClass(self::class));
        }
        return $manifest;
    }

    /** The absolute path of a track file the manifest names. */
    public function trackPath(EmbeddedTextManifest $manifest, EmbeddedTextTrack $track): string
    {
        return $this->store->trackPath($manifest->key, $track);
    }

    /** The absolute path of a timing track's kept PGS stream, or null when none was kept. */
    public function imagePath(EmbeddedTextManifest $manifest, EmbeddedTextTrack $track): ?string
    {
        return $this->store->imagePath($manifest->key, $track);
    }

    private function start(EmbeddedTextKey $key, string $videoPath): EmbeddedTextLookup
    {
        $requestWrite = $this->store->writeRequest($key, $videoPath)->log($this->resultHandler, __METHOD__);
        if ($requestWrite->isFailure()) {
            $this->logger->error('Cannot write the embedded text request under ' . LogText::path($this->store->entryDirectory($key)), LogCategory::forClass(self::class));

            return EmbeddedTextLookup::failed($key, 'The subtitle cache cannot be written.');
        }

        $launched = $this->launcher->launch($key, $this->background)->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            $reason = 'The subtitle extraction could not start.';
            $this->store->recordFailure($key, $reason)->log($this->resultHandler, __METHOD__);

            return EmbeddedTextLookup::failed($key, $reason);
        }

        return EmbeddedTextLookup::pending($key);
    }
}
