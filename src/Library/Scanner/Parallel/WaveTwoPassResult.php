<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Core\Utils\Cast;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaServer\Support\MediaServerSyncStats;

/**
 * What one {@see WaveTwoPass} a lane made wrote, which the lane's summary carries to the scanning
 * process, so it keeps the books on the pass as if it had made the pass itself: the rows to
 * announce, the outcome's counts, and for a media server what each connection read, which the
 * settle of the owed reads, the first fills, and the change feed reads.
 *
 * A media server's pass that threw has no stats, as a pass the scanning process makes that throws
 * reads as failing every connection of its type.
 */
final readonly class WaveTwoPassResult
{
    /**
     * @param array<string, MediaServerSyncStats>|null $serverStats A media server's stats by
     *        config key, or null when its pass threw.
     */
    public function __construct(
        public WaveTwoPassKind        $kind,
        public ?MediaManagerSyncStats $managerStats = null,
        public ?array                 $serverStats = null,
    ) {}

    /** @return array<string, mixed> The result as plain values, which {@see fromSaved()} reads back. */
    public function toSaved(): array
    {
        $servers = null;
        if ($this->serverStats !== null) {
            $servers = [];
            foreach ($this->serverStats as $key => $stats) {
                $servers[] = [(string) $key, $stats->toSummary()];
            }
        }

        return [
            'kind' => $this->kind->value,
            'manager' => $this->managerStats?->toSummary(),
            'servers' => $servers,
        ];
    }

    /** The result {@see toSaved()} wrote, or null for a value of another shape. */
    public static function fromSaved(mixed $saved): ?self
    {
        $kind = is_array($saved) ? WaveTwoPassKind::tryFrom(Cast::toString($saved['kind'] ?? '')) : null;
        if (!is_array($saved) || $kind === null) {
            return null;
        }
        $servers = null;
        if (is_array($saved['servers'] ?? null)) {
            $servers = [];
            foreach ($saved['servers'] as $pair) {
                $key = is_array($pair) ? Cast::toString($pair[0] ?? '') : '';
                if (is_array($pair) && $key !== '') {
                    $servers[$key] = MediaServerSyncStats::fromSummary($pair[1] ?? null);
                }
            }
        }

        return new self(
            $kind,
            is_array($saved['manager'] ?? null) ? MediaManagerSyncStats::fromSummary($saved['manager']) : null,
            $servers,
        );
    }
}
