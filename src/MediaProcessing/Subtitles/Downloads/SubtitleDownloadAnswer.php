<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

/**
 * What a {@see SubtitleDownloadHistory} answered about one subtitle.
 *
 * Only a {@see SubtitleDownloadOutcome::Found} answer carries the download: the provider as the
 * service names it, such as `opensubtitlescom`, the score as a percentage of the most the
 * service gives, and the parts of the video the subtitle matched and did not match, such as
 * `series`, `season`, `episode`, and `release_group`. `sync` is what the service's own sync did
 * to the subtitle since its download, or null when the history holds no sync of it.
 */
final readonly class SubtitleDownloadAnswer
{
    /**
     * @param list<string> $matches
     * @param list<string> $missedMatches
     */
    public function __construct(
        public SubtitleDownloadOutcome $outcome,
        public string $provider = '',
        public ?float $score = null,
        public array $matches = [],
        public array $missedMatches = [],
        public SubtitleDownloadAction $action = SubtitleDownloadAction::Downloaded,
        public ?SubtitleSyncShift $sync = null,
    ) {}

    public static function notListed(): self
    {
        return new self(SubtitleDownloadOutcome::NotListed);
    }

    public static function otherIds(): self
    {
        return new self(SubtitleDownloadOutcome::OtherIds);
    }
}
