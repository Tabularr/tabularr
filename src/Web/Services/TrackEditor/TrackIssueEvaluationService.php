<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Utils\NameMark;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisService;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionQueue;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextLookup;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\TrackEdit\Issues\TrackIssue;
use App\Tasks\TrackEdit\Issues\TrackIssueEvidence;
use App\Tasks\TrackEdit\Issues\TrackIssueLabels;
use App\Tasks\TrackEdit\Issues\TrackIssueRef;
use App\Tasks\TrackEdit\Issues\TrackIssueSource;
use App\Tasks\TrackEdit\Issues\TrackMetadataIssueEvaluator;
use App\Tasks\TrackEdit\Issues\TrackOutputProjection;
use App\Tasks\TrackEdit\Issues\TrackSubtitleIssueEvaluator;
use App\Tasks\TrackEdit\StreamKind;

/** Coordinates metadata checks with completed cached content without starting extraction. */
class TrackIssueEvaluationService
{
    public function __construct(
        private readonly TrackMetadataIssueEvaluator $metadata,
        private readonly TrackSubtitleIssueEvaluator $subtitles,
        private readonly EmbeddedSubtitleAnalysisService $analysisResults,
        private readonly EmbeddedTextCache $cache,
        private readonly EmbeddedTextStore $store,
        private readonly EmbeddedTextExtractionQueue $queue,
        private readonly MercureSettings $mercure,
        private readonly ResultHandler $resultHandler,
    ) {}

    public function evaluate(TrackOutputProjection $projection): TrackIssueReport
    {
        $source = $projection->source;
        $fileId = $source->mediaFileId;
        $analysisResults = $this->analysisResults->ready($fileId, $source->path);
        $blankKeys = array_keys(array_filter($analysisResults, static fn($analysis): bool => $analysis->blank));
        $issues = [...$this->metadata->evaluate($projection, $blankKeys), ...$this->subtitles->evaluate($projection, $analysisResults)];
        foreach ($source->warnings as $warning) {
            $issues[] = new TrackIssue(
                $warning->issueCode(),
                $fileId,
                [],
                $warning->message(),
                new TrackIssueEvidence(['warning' => $warning->value]),
                [new TrackIssueSource('metadata')],
                discriminator: $warning->value,
            );
        }
        $key = EmbeddedTextKey::forFile($fileId, $source->path);
        $manifest = $this->cache->ready($fileId, $source->path);
        $failure = null;
        $request = null;
        if ($key !== null) {
            $failure = $this->store->readFailure($key, $problem);
            Result::success($problem ?? '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            $request = $this->store->readRequest($key, $problem);
            Result::success($problem ?? '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        }
        $pending = $key !== null && ($this->store->isExtractionRunning($key) || $this->queue->isQueued($key)
            || ($request !== null && time() - $request['requested_at'] < SettingsRegistry::EMBEDDED_TEXT_START_GRACE_SECONDS));
        $availability = [];
        $labels = TrackIssueLabels::forProjection($projection);
        foreach ($projection->tracks as $track) {
            if ($track->streamKind !== StreamKind::Text) {
                continue;
            }
            $ref = TrackIssueRef::fromSnapshot($track);
            $analysis = $analysisResults[$ref->identity()] ?? null;
            $state = match (true) {
                $analysis !== null => 'Ready',
                $key === null => 'Unavailable',
                $pending => 'Pending',
                $failure !== null => 'Failed',
                $manifest !== null => 'Unavailable',
                $request !== null => 'Failed',
                default => 'Not analyzed',
            };
            $detail = match (true) {
                $analysis !== null && !$analysis->readableText => 'Its cues are pictures, so its timing is checked and its language and dialogue are not.',
                $analysis !== null && !$analysis->dialogueAvailable => 'Its timing and text are checked. Its dialogue could not be told apart, so the checks that compare it are off.',
                $state === 'Unavailable' => 'This track has no text these checks can read.',
                $failure !== null && $state === 'Failed' => $failure['reason'],
                $state === 'Failed' => NameMark::fromStars('The track could not be read. *Check Subtitle Content* tries again.'),
                $state === 'Pending' => 'Waiting or being read. The checks update when it finishes.',
                default => '',
            };
            $availability[] = ['track_key' => $ref->identity(), 'track_order' => $ref->order, 'label' => $labels->of($track), 'state' => $state, 'detail' => $detail,
                'cache_key' => $key?->directoryName() ?? '', 'mercure_url' => $this->mercure->subscribeUrl([MercureTopics::embeddedText($fileId)])];
        }
        return new TrackIssueReport($issues, [$fileId => $availability]);
    }

    /** Explicit user action only; callers have already authorized the source snapshot. */
    public function start(int $fileId, string $path): EmbeddedTextLookup
    {
        return $this->cache->lookup($fileId, $path);
    }
}
