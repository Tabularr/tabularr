<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Library\ValueObjects\ScanPhase;

/**
 * One concurrently-running slice of a scan's enrichment work: one connection type in one
 * child process. See docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel".
 *
 * Only an album this scan is still reading depends on the mediainfo phase's output, so
 * everything else runs at the same time. The parent process keeps the mediainfo phase,
 * because it owns the worker pool and the database writes that follow it, and each lane here
 * goes to a child process.
 *
 * There is one lane per connection phase of {@see ScanPhase}, so one per media manager, media
 * server, and metadata provider type. A metadata provider's lane works its pass in rounds as the
 * other lanes answer, and runs until the parent says every source has answered. The providers share no API host, and on a force pass, where mediainfo is
 * often a nine-file gap fill and the satellites are the hours, running each provider in its
 * own lane makes the slowest provider the whole cost rather than the sum of a lane's
 * providers. Two connections of one type, such as Plex Main and Plex Music, share their
 * type's lane.
 *
 * The media manager whose albums a scan may defer runs every album outside the deferred set,
 * and each media server holds its music sections back when any album is deferred.
 *
 * The values are IPC vocabulary between a parent and a child of the same build, naming the
 * lane in the scope file the parent writes and in the log lines of both. Each is its phase's
 * value, and there is one instance per value, so `===` compares two lanes.
 */
final class EnrichmentLane
{
    /** @var array<string, self> */
    private static array $instances = [];

    public readonly string $value;

    private function __construct(private readonly ScanPhase $phase)
    {
        $this->value = $phase->value;
    }

    /** The lane for a satellite phase, or null for a phase no lane runs. */
    public static function forPhase(ScanPhase $phase): ?self
    {
        if ($phase->mediaManagerType() === null && $phase->mediaServerType() === null && $phase->metadataProviderType() === null) {
            return null;
        }

        return self::$instances[$phase->value] ??= new self($phase);
    }

    /** The lane a scope file or log line names, or null for a value no lane has. */
    public static function tryFrom(string $value): ?self
    {
        $phase = ScanPhase::tryFrom($value);

        return $phase === null ? null : self::forPhase($phase);
    }

    /** The progress phase this lane reports against. */
    public function phase(): ScanPhase
    {
        return $this->phase;
    }

    public function isMediaManager(): bool
    {
        return $this->phase->mediaManagerType() !== null;
    }

    /** Whether the lane is a metadata provider's, which runs beside the sources it reads. */
    public function isMetadataProvider(): bool
    {
        return $this->phase->metadataProviderType() !== null;
    }

    public function label(): string
    {
        return $this->phase->shortLabel();
    }
}
