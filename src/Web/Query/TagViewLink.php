<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\RowCast;

/**
 * One connection's link shown inside a local tag row.
 *
 * `appName` is the name a Sonarr, Radarr, or Lidarr catalog now shows for a held link's tag id,
 * and empty for every other link. `appGone` says the link is held because its tag number is gone
 * from a catalog that still lists other tags, or from an app that has no tags at all, which
 * `appEmpty` says. A held link shows the name it was made on.
 * `keepAdds` is how many titles Keep New Name would put into the app tag that holds the number
 * now, which {@see TagEditorQuery} counts for a held link that sends. `waitingPushes` is how many
 * titles wait for this tag to change in the app after a try that did not reach it, and
 * `waitingReason` is what the newest such try said, which {@see TagEditorQuery} reads.
 */
final readonly class TagViewLink
{
    public function __construct(
        public int $id,
        public int $connectionId,
        public string $connectionName,
        public string $connectionType,
        public string $remoteKey,
        public string $remoteName,
        public string $direction,
        public int $titleCount,
        public string $appName = '',
        public bool $appGone = false,
        public int $keepAdds = 0,
        public bool $appEmpty = false,
        public int $waitingPushes = 0,
        public string $waitingReason = '',
    ) {}

    /**
     * Whether the app names this link's tag id otherwise or no longer has it, so the link sends
     * nothing, and pulls nothing unless its app has no tags at all, as `appEmpty` says.
     */
    public function isHeld(): bool
    {
        return $this->appName !== '' || $this->appGone;
    }

    /** A copy that says how many titles Keep New Name would put into the app tag. */
    public function withKeepAdds(int $keepAdds): self
    {
        return new self(
            $this->id,
            $this->connectionId,
            $this->connectionName,
            $this->connectionType,
            $this->remoteKey,
            $this->remoteName,
            $this->direction,
            $this->titleCount,
            $this->appName,
            $this->appGone,
            $keepAdds,
            $this->appEmpty,
            $this->waitingPushes,
            $this->waitingReason,
        );
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['id'] ?? null),
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['connection_name'] ?? null),
            RowCast::string($row['connection_type'] ?? null),
            RowCast::string($row['remote_key'] ?? null),
            RowCast::string($row['remote_name'] ?? null),
            RowCast::string($row['direction'] ?? null),
            RowCast::int($row['title_count'] ?? null),
            RowCast::string($row['app_name'] ?? null),
            RowCast::bool($row['app_gone'] ?? null),
            0,
            RowCast::bool($row['app_empty'] ?? null),
            RowCast::int($row['waiting_pushes'] ?? null),
            RowCast::string($row['waiting_reason'] ?? null),
        );
    }
}
