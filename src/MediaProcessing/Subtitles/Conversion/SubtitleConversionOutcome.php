<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

/**
 * What one run of `SubtitlesWorkflow::extractConvertCleanEmbed()` or `extractCleanEmbed()`
 * did to a video.
 *
 * `converted` holds the tracks whose format was converted and `cleaned` the others the
 * cleaner rewrote. `left` holds each track the workflow looked at and left as it was, with
 * the reason. On a dry run `converted` and `cleaned` say what a real run would change. An
 * unchanged outcome changed nothing, and an empty `left` there means no track matched.
 * `embeddedFile` is the rewritten video, and null when nothing was embedded.
 * `thresholdRemovals` holds each cue the cleaner removed with a score of exactly the Removal
 * Score Threshold, as {@see \App\MediaProcessing\Subtitles\Cleaning\ThresholdRemovalWords::entry()}
 * gives it, which a task that waits when unsure holds the video for. `addedTracks` holds each SRT
 * track an add beside its source wrote, where it stands among the subtitle tracks of the video
 * and where its source stands, which the task monitor and Staged Files open it by.
 */
final readonly class SubtitleConversionOutcome
{
    /**
     * @param list<SubtitleTrackSummary> $converted
     * @param list<SubtitleTrackSummary> $cleaned
     * @param list<array{track: SubtitleTrackSummary, reason: TrackLeftReason}> $left
     * @param list<array{at: float, text: string, track: string}> $thresholdRemovals
     * @param list<array{ordinal: int, sourceOrdinal: int, name: string, sourceFormat: string}> $addedTracks
     */
    private function __construct(
        public array   $converted,
        public array   $cleaned,
        public array   $left,
        public ?string $embeddedFile,
        private bool   $dryRun,
        public array   $thresholdRemovals = [],
        public array   $addedTracks = [],
    ) {}

    /**
     * @param list<SubtitleTrackSummary> $converted
     * @param list<SubtitleTrackSummary> $cleaned
     * @param list<array{track: SubtitleTrackSummary, reason: TrackLeftReason}> $left
     */
    public static function embedded(array $converted, array $cleaned, string $embeddedFile, array $left = []): self
    {
        return new self($converted, $cleaned, $left, $embeddedFile, false);
    }

    /**
     * @param list<SubtitleTrackSummary> $converted
     * @param list<SubtitleTrackSummary> $cleaned
     * @param list<array{track: SubtitleTrackSummary, reason: TrackLeftReason}> $left
     */
    public static function dryRun(array $converted, array $cleaned, array $left = []): self
    {
        return new self($converted, $cleaned, $left, null, true);
    }

    /**
     * Nothing converted or cleaned, on a real run or a dry run.
     *
     * @param list<array{track: SubtitleTrackSummary, reason: TrackLeftReason}> $left
     */
    public static function unchanged(array $left): self
    {
        return new self([], [], $left, null, false);
    }

    /**
     * The same outcome with more tracks left as they were, such as the tracks a task left before
     * the workflow ran.
     *
     * @param list<array{track: SubtitleTrackSummary, reason: TrackLeftReason}> $left
     */
    public function withLeft(array $left): self
    {
        return new self($this->converted, $this->cleaned, [...$this->left, ...$left], $this->embeddedFile, $this->dryRun, $this->thresholdRemovals, $this->addedTracks);
    }

    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    /** Whether any track was converted or cleaned, or would be on a dry run. */
    public function hasChanges(): bool
    {
        return $this->converted !== [] || $this->cleaned !== [];
    }

    /**
     * The same outcome with the cues the cleaner removed at exactly the threshold.
     *
     * @param list<array{at: float, text: string, track: string}> $removals
     */
    public function withThresholdRemovals(array $removals): self
    {
        return new self($this->converted, $this->cleaned, $this->left, $this->embeddedFile, $this->dryRun, $removals, $this->addedTracks);
    }

    /**
     * The same outcome with where each added SRT track stands in the video.
     *
     * @param list<array{ordinal: int, sourceOrdinal: int, name: string, sourceFormat: string}> $addedTracks
     */
    public function withAddedTracks(array $addedTracks): self
    {
        return new self($this->converted, $this->cleaned, $this->left, $this->embeddedFile, $this->dryRun, $this->thresholdRemovals, $addedTracks);
    }
}
