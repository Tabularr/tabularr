<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;

/**
 * What one run of `SubtitlesWorkflow::extractFixEmbed()` did to a video.
 *
 * `fixed` holds the tracks SubFixer changed, and `unchanged` the tracks it looked at and
 * left, each with the reason. On a dry run `fixed` says what a real run would change, and
 * `embeddedFile` is null because nothing was embedded.
 */
final readonly class EmbeddedFixOutcome
{
    /**
     * @param list<SubtitleTrackSummary> $fixed
     * @param list<array{track: SubtitleTrackSummary, reason: string}> $unchanged
     */
    private function __construct(
        public array   $fixed,
        public array   $unchanged,
        public ?string $embeddedFile,
    ) {}

    /**
     * @param list<SubtitleTrackSummary> $fixed
     * @param list<array{track: SubtitleTrackSummary, reason: string}> $unchanged
     */
    public static function embedded(array $fixed, array $unchanged, string $embeddedFile): self
    {
        return new self($fixed, $unchanged, $embeddedFile);
    }

    /**
     * @param list<SubtitleTrackSummary> $fixed
     * @param list<array{track: SubtitleTrackSummary, reason: string}> $unchanged
     */
    public static function dryRun(array $fixed, array $unchanged): self
    {
        return new self($fixed, $unchanged, null);
    }

    /** @param list<array{track: SubtitleTrackSummary, reason: string}> $unchanged */
    public static function unchanged(array $unchanged): self
    {
        return new self([], $unchanged, null);
    }

    public function isDryRun(): bool
    {
        return $this->fixed !== [] && $this->embeddedFile === null;
    }
}
