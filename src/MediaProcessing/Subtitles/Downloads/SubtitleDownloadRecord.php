<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * One stored read of a subtitle manager's history, a row of `media_subtitle_downloads`, with what
 * the service's own sync did to the subtitle when its history holds a sync of it.
 *
 * `connectionId` is the `connections.id` of the subtitle manager whose history the read came
 * from, and `connectionType` that connection's type, such as `bazarr`, so a New Subtitles row
 * names the subtitle manager that holds the subtitle whatever listed the row, a scan included.
 * The type is empty when the connection's row is gone.
 */
final readonly class SubtitleDownloadRecord
{
    /**
     * @param list<string> $matches
     * @param list<string> $missedMatches
     */
    public function __construct(
        public string $subtitleHash,
        public SubtitleDownloadOutcome $outcome,
        public string $provider,
        public ?float $score,
        public array $matches,
        public array $missedMatches,
        public ?SubtitleDownloadAction $action,
        public int $asked,
        public string $readAt,
        public ?SubtitleSyncShift $sync = null,
        public int $connectionId = 0,
        public string $connectionType = '',
    ) {}

    /**
     * Whether the subtitle manager's history holds this subtitle, as a download, an upgrade, a
     * manual choice, or an upload, so the subtitle manager can be asked about it.
     */
    public function heldByManager(): bool
    {
        return $this->outcome === SubtitleDownloadOutcome::Found;
    }

    /**
     * Whether someone uploaded the subtitle in the subtitle manager, which Bazarr records with the
     * provider `manual`. Such a subtitle came from no provider, so a blacklist entry for it keeps
     * nothing from being downloaded again.
     */
    public function isUpload(): bool
    {
        return $this->heldByManager() && $this->action === SubtitleDownloadAction::Uploaded;
    }

    /**
     * The record a stored row holds, or null for a row whose outcome no version wrote.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): ?self
    {
        $outcome = SubtitleDownloadOutcome::tryFrom(RowCast::string($row['outcome'] ?? null));
        if ($outcome === null) {
            return null;
        }

        return new self(
            RowCast::string($row['subtitle_hash'] ?? null),
            $outcome,
            RowCast::string($row['provider'] ?? null),
            RowCast::nullableFloat($row['score'] ?? null),
            self::words(RowCast::string($row['matches_json'] ?? null)),
            self::words(RowCast::string($row['missed_matches_json'] ?? null)),
            SubtitleDownloadAction::tryFrom(RowCast::string($row['action'] ?? null)),
            RowCast::int($row['asked'] ?? null),
            RowCast::string($row['read_at'] ?? null),
            self::sync($row),
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['connection_type'] ?? null),
        );
    }

    /**
     * The sync the row holds, or null when the history held none.
     *
     * @param array<string, mixed> $row
     */
    private static function sync(array $row): ?SubtitleSyncShift
    {
        $offset = RowCast::nullableInt($row['sync_offset_ms'] ?? null);

        return $offset === null ? null : new SubtitleSyncShift($offset, RowCast::nullableFloat($row['sync_scale'] ?? null) ?? 0.0);
    }

    /** @return list<string> */
    private static function words(string $json): array
    {
        $decoded = Json::decodeValue($json, $error);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }
}
