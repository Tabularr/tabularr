<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Embedded;

use App\Config\SettingsRegistry;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCueReader;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;

/** Reads completed extractions only and persists derived facts before cache pruning. */
class EmbeddedSubtitleAnalysisService
{
    public function __construct(
        private readonly EmbeddedTextCache $cache,
        private readonly EmbeddedTextCueReader $reader,
        private readonly EmbeddedSubtitleAnalysisFactory $factory,
        private readonly EmbeddedSubtitleAnalysisRepository $repository,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return array<string,EmbeddedSubtitleAnalysis> */
    public function ready(int $fileId, string $path): array
    {
        $key = EmbeddedTextKey::forFile($fileId, $path);
        if ($key === null) {
            return [];
        }
        $stored = $this->repository->find($key)->log($this->resultHandler, __METHOD__);
        $analysisResults = $stored->isSuccess() ? $stored->getValue() : [];
        $manifest = $this->cache->ready($fileId, $path);
        return $manifest === null ? $analysisResults : $this->analyze($manifest, $analysisResults);
    }

    /**
     * @param array<string,EmbeddedSubtitleAnalysis> $existing
     * @return array<string,EmbeddedSubtitleAnalysis>
     */
    public function analyze(EmbeddedTextManifest $manifest, array $existing = []): array
    {
        foreach ($manifest->tracks as $track) {
            $key = 'text:' . ($track->uniqueId !== null && $track->uniqueId !== '' ? 'uid:' . $track->uniqueId : 'order:' . $track->streamOrder);
            // An image track analyzed before its images were kept is read again for them.
            $kept = $existing[$key] ?? null;
            if ($track->kind === EmbeddedTextTrackKind::Unsupported || ($kept !== null && ($track->kind !== EmbeddedTextTrackKind::Timing || $kept->images !== null))) {
                continue;
            }
            $path = $this->cache->trackPath($manifest, $track);
            $size = @filesize($path);
            if ($size === false || $size > SettingsRegistry::EMBEDDED_SUBTITLE_ANALYSIS_MAX_TRACK_BYTES) {
                continue;
            }
            $cues = $this->reader->read($track, $path)->log($this->resultHandler, __METHOD__);
            if ($cues->isFailure()) {
                continue;
            }
            $contents = $track->kind === EmbeddedTextTrackKind::Text ? @file_get_contents($path) : '';
            if ($contents === false) {
                continue;
            }
            $analysis = $this->factory->create($key, $track->format, $cues->getValue(), $contents, $track->kind === EmbeddedTextTrackKind::Text);
            $this->repository->save($manifest->key, $analysis)->log($this->resultHandler, __METHOD__);
            $existing[$key] = $analysis;
        }
        return $existing;
    }
}
