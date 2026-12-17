<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueHolds;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\SubtitleTrack;

/** Fixes extracted SRT text with the preview options and the container's overlap constraints. */
final class EmbeddedSubtitleFixer
{
    public const string OVERLAPS_REMAIN = 'The fixed track still has overlapping cues after overlap removal, and an MP4 shows one cue at a time';

    public const string OVERLAP_REMOVAL_DISABLED = 'The fixed track would have overlapping cues, which an MP4 cannot show. Remove MP4 cue overlaps is off';

    private const string CATEGORY = self::class;

    public function __construct(
        private readonly FixPreview $fixPreview,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The fixed text of one extracted track, or a no-op saying why it is left as it is.
     *
     * `$oneCueAtATime` is true for an MP4. Its fixed track may not keep overlapping cues:
     * `$removeOverlaps` removes them, and otherwise the track fails the video. `$holds` names the
     * cues a person edited in Edit Subtitles and the changes a person left out, which stay as the
     * person left them. `$onThresholdRemovals` is handed the cues the clean removed with a score of
     * exactly the Removal Score Threshold, as {@see \App\MediaProcessing\Subtitles\Cleaning\ThresholdRemovalWords::entry()}
     * gives them, with the threshold, when the track is fixed, so a run that waits when unsure can hold the video.
     *
     * @param array<string, mixed> $taskOptions
     * @param (\Closure(list<array{at: float, text: string, track: string}>, int): void)|null $onThresholdRemovals
     * @return Result<string>
     */
    public function fix(SubtitleTrack $track, string $text, array $taskOptions, bool $oneCueAtATime, bool $removeOverlaps, ?CueHolds $holds = null, ?\Closure $onThresholdRemovals = null): Result
    {
        $name = $track->getSubtitleFile()->getBaseName();
        $preview = $this->fixPreview->fromText($text, $name, $taskOptions, $oneCueAtATime && $removeOverlaps, $holds)
            ->log($this->resultHandler, __METHOD__);
        if ($preview->isFailure()) {
            return Result::commandFailure('Could not fix the subtitle track')->withCause($preview);
        }

        $fix = $preview->getValue();
        if ($fix['cleanSkipped'] !== '') {
            $this->logger->verbose($fix['cleanSkipped'], LogCategory::forClass(self::CATEGORY));
        }
        if ($fix['refused'] !== '') {
            return Result::noOp($fix['refused'], LogLevel::Info)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        // A track whose cues all stay as they were differs only in layout, such as the line
        // endings mkvextract writes, which is no reason to rewrite the video.
        $changed = array_filter($fix['groups'], static fn(FixPreviewGroup $group): bool => $group->changed);
        if (!$fix['wouldWrite'] || $changed === []) {
            return Result::noOp('Nothing to fix.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        if ($oneCueAtATime && self::overlaps($fix['after'])) {
            return Result::invalidArgumentFailure($removeOverlaps ? self::OVERLAPS_REMAIN : self::OVERLAP_REMOVAL_DISABLED, LogLevel::Error)
                ->withFailureReason($removeOverlaps ? EmbeddedFixFailureReason::OverlapsRemain : EmbeddedFixFailureReason::OverlapRemovalDisabled)
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($onThresholdRemovals !== null && $fix['thresholdRemovals'] !== []) {
            $onThresholdRemovals($fix['thresholdRemovals'], $fix['purgeThreshold']);
        }

        return Result::successWithString($fix['afterText'], 'Fixed ' . LogText::name($name) . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** Whether any cue starts before an earlier one ends. */
    private static function overlaps(CueList $cues): bool
    {
        $list = $cues->cues;
        usort($list, static fn(Cue $a, Cue $b): int => $a->startMs <=> $b->startMs);
        $end = null;
        foreach ($list as $cue) {
            if ($end !== null && $cue->startMs < $end) {
                return true;
            }
            $end = max($end ?? 0, $cue->endMs);
        }

        return false;
    }
}
