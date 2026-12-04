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
 */
final readonly class SubtitleConversionOutcome
{
    /**
     * @param list<SubtitleTrackSummary> $converted
     * @param list<SubtitleTrackSummary> $cleaned
     * @param list<array{track: SubtitleTrackSummary, reason: TrackLeftReason}> $left
     */
    private function __construct(
        public array   $converted,
        public array   $cleaned,
        public array   $left,
        public ?string $embeddedFile,
        private bool   $dryRun,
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

    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    /** Whether any track was converted or cleaned, or would be on a dry run. */
    public function hasChanges(): bool
    {
        return $this->converted !== [] || $this->cleaned !== [];
    }
}
