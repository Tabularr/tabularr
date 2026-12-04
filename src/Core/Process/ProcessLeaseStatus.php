<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * The read model for one `process_leases` row: who holds a role's lease and how fresh their
 * heartbeat is.
 *
 * Each supervisor reads it to decide whether to launch, and the Schedules settings page
 * reads it to show scheduler health.
 */
final readonly class ProcessLeaseStatus
{
    /**
     * @param ?ServerProcess $server The web server the holder belongs to, on the holder's
     *        host, or null when the holder named none.
     */
    public function __construct(
        public string  $instanceToken,
        public int     $holderPid,
        public string  $holderHost,
        public ?string $heartbeatAt,
        public ?ServerProcess $server = null,
    ) {}

    /**
     * @param array<string, mixed> $row A raw SQLite associative row.
     */
    public static function fromRow(array $row): self
    {
        $serverPid = RowCast::int($row['server_pid'] ?? null);

        return new self(
            instanceToken: RowCast::string($row['instance_token'] ?? null),
            holderPid    : RowCast::int($row['holder_pid'] ?? null),
            holderHost   : RowCast::string($row['holder_host'] ?? null),
            heartbeatAt  : RowCast::nullableString($row['heartbeat_at'] ?? null),
            server       : $serverPid > 0 ? new ServerProcess($serverPid, RowCast::string($row['server_start_mark'] ?? null)) : null,
        );
    }

    /**
     * The seconds since the last heartbeat, or null when there has never been one.
     */
    public function heartbeatAgeSeconds(): ?int
    {
        if ($this->heartbeatAt === null) {
            return null;
        }
        $ts = DbClock::parse($this->heartbeatAt);
        if ($ts === null) {
            return null;
        }
        return max(0, time() - $ts);
    }

    /**
     * Whether the lease is stale, meaning it has no live holder. It never heartbeated, the
     * heartbeat is older than $staleSeconds, or it lies more than $staleSeconds ahead.
     *
     * A heartbeat that far ahead was written while the clock ran ahead, and a live holder
     * renews it with the right time within one window, so only a holder that died then
     * keeps it there.
     */
    public function isStale(int $staleSeconds): bool
    {
        $age = $this->heartbeatAgeSeconds();
        if ($age === null || $age >= $staleSeconds) {
            return true;
        }
        $ts = DbClock::parse((string) $this->heartbeatAt);

        return $ts !== null && $ts - time() > $staleSeconds;
    }
}
