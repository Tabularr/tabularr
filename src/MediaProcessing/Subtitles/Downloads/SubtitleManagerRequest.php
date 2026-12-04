<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;

/**
 * One request the New Subtitles page sent a subtitle manager for one of its rows, a row of
 * `runtime.media_subtitle_requests`.
 *
 * `offsetMs` and `speed` are what Tabularr measured a sync to have moved, by comparing the
 * subtitle before the sync with the subtitle after it, as Basic Sync names a change, and are null
 * when the request is no sync, has not ended, or the comparison was not sure.
 */
final readonly class SubtitleManagerRequest
{
    public function __construct(
        public int $id,
        public int $newSubtitleId,
        public int $mediaFileId,
        public SubtitleManagerRequestAction $action,
        public SubtitleManagerRequestState $state,
        public int $askedAt,
        public ?int $endedAt,
        public string $message,
        public ?int $offsetMs,
        public ?SubtitleSpeed $speed,
        public bool $keptBefore,
    ) {}

    /**
     * The request a stored row holds, or null for a row whose action or state no version wrote.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): ?self
    {
        $action = SubtitleManagerRequestAction::tryFrom(RowCast::string($row['action'] ?? null));
        $state = SubtitleManagerRequestState::tryFrom(RowCast::string($row['state'] ?? null));
        if ($action === null || $state === null) {
            return null;
        }
        $speed = RowCast::string($row['speed'] ?? null);

        return new self(
            RowCast::int($row['id'] ?? null),
            RowCast::int($row['new_subtitle_id'] ?? null),
            RowCast::int($row['media_file_id'] ?? null),
            $action,
            $state,
            RowCast::int($row['asked_at'] ?? null),
            RowCast::nullableInt($row['ended_at'] ?? null),
            RowCast::string($row['message'] ?? null),
            RowCast::nullableInt($row['offset_ms'] ?? null),
            $speed === '' ? null : SubtitleSpeed::tryFrom($speed),
            RowCast::int($row['kept_before'] ?? null) === 1,
        );
    }

    public function waits(): bool
    {
        return $this->state === SubtitleManagerRequestState::Waiting;
    }
}
