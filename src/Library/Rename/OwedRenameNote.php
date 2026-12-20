<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Utils\Cast;

/**
 * What a row of the owed work ledger says about the run that left a rename unfinished, and about the
 * attempts to finish it since: the run, whether it asks connections to rescan, the volumes the files
 * are on, why the last attempt could not finish it, and when the next one may begin.
 *
 * {@see OwedNameTrade} and {@see OwedSidecarMoves} hold it.
 */
final readonly class OwedRenameNote
{
    /** The seconds until the next attempt after the first one that could not finish a row. */
    private const int FIRST_RETRY_SECONDS = 30;

    /** The longest time between two attempts, so a disk that is back or a file that was closed is noticed soon. */
    private const int LONGEST_RETRY_SECONDS = 900;

    /**
     * @param int $jobId The run that wrote the row, or 0 for one without a job.
     * @param bool $asks Whether that run asks connections to rescan.
     * @param array<string, string> $volumes The volume each folder of the files was on, '' for one that could not be read.
     * @param int $unfinishedSince When an attempt first could not finish the row, as a Unix time, or 0.
     * @param string $why Why the last attempt could not, as it reads after "because", or ''.
     * @param int $tries How many attempts could not.
     * @param int $retryAt When the next attempt may begin, as a Unix time, or 0 for now.
     * @param bool $isFollowed Whether the library lists the files where they ended.
     */
    public function __construct(
        public int $jobId = 0,
        public bool $asks = true,
        public array $volumes = [],
        public int $unfinishedSince = 0,
        public string $why = '',
        public int $tries = 0,
        public int $retryAt = 0,
        public bool $isFollowed = false,
    ) {}

    /** @param array<mixed> $detail The row's `detail`, where a row of an earlier version lacks most of it. */
    public static function from(array $detail): self
    {
        return new self(
            Cast::toInt($detail['job_id'] ?? 0),
            Cast::toBool($detail['asks'] ?? true),
            array_map(Cast::toString(...), Cast::toStringKeyedArray(is_array($detail['volumes'] ?? null) ? $detail['volumes'] : [])),
            Cast::toInt($detail['unfinished_since'] ?? 0),
            Cast::toString($detail['why'] ?? ''),
            Cast::toInt($detail['tries'] ?? 0),
            Cast::toInt($detail['retry_at'] ?? 0),
            Cast::toBool($detail['followed'] ?? false),
        );
    }

    /** @return array{job_id: int, asks: bool, volumes: \stdClass} What a new row holds of it. */
    public function stored(): array
    {
        return ['job_id' => $this->jobId, 'asks' => $this->asks, 'volumes' => (object) $this->volumes];
    }

    /** Whether the next attempt may begin at `$now`, a Unix time. */
    public function isDue(int $now): bool
    {
        return $this->retryAt <= $now;
    }

    /** The seconds between the attempt number `$tries` and the one after it. */
    public static function secondsAfter(int $tries): int
    {
        return min(self::LONGEST_RETRY_SECONDS, self::FIRST_RETRY_SECONDS * 2 ** min(10, max(0, $tries - 1)));
    }
}
