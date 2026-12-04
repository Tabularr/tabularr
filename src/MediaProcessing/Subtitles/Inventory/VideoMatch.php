<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * The result of matching one subtitle file to videos.
 *
 * A matched result names every video it matched, which is more than one only when videos
 * share a stem, such as `Film.mkv` beside `Film.mp4`. An unmatched one carries the reason
 * the user reads beside the file, and no evidence.
 */
final readonly class VideoMatch
{
    /** @param list<VideoMatchCandidate> $videos */
    public function __construct(
        public MatchOutcome $outcome,
        public array $videos,
        public string $reason,
        public ?MatchEvidence $evidence = null,
    ) {}

    /** @param non-empty-list<VideoMatchCandidate> $videos */
    public static function matched(array $videos, MatchEvidence $evidence): self
    {
        return new self(MatchOutcome::Matched, $videos, '', $evidence);
    }

    public static function unmatched(MatchOutcome $outcome, string $reason): self
    {
        return new self($outcome, [], $reason);
    }

    public function isMatched(): bool
    {
        return $this->outcome === MatchOutcome::Matched;
    }
}
