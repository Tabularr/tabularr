<?php

declare(strict_types=1);

namespace App\Library\Models;

use App\Library\ValueObjects\ScanPhase;
use App\MediaManager\UnlistedTitles;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderSyncStats;

/**
 * What one enrichment phase did over a whole scan, summed across its passes.
 *
 * `$refreshed` counts the titles, or for media info the files, the phase wrote. `$changed` is
 * the subset whose values differed, and it is null for a phase that does not report a change.
 * `$failed` counts the ones it tried and could not refresh. `$endedBy` says why a metadata provider
 * stopped before it had asked about every title in scope, and is null for a pass that ran to its end.
 * `$unreadPages` counts the requests of a media server read that went unanswered, each of which
 * leaves the rows it would have refreshed as they were and its library for the next run to read
 * again, see {@see \App\MediaServer\Support\MediaServerSyncStats::failedRead()}.
 * `$unlisted` holds the titles each media manager answered that it does not have, which are no
 * failures, with the connections and the library folders that have none at all, as a wrong path
 * mapping makes a manager answer.
 */
final readonly class EnrichmentOutcome
{
    public function __construct(
        public ScanPhase $phase,
        public int       $refreshed,
        public int       $failed = 0,
        public ?int      $changed = null,
        public ?MetadataProviderFailure $endedBy = null,
        public int       $unreadPages = 0,
        public UnlistedTitles $unlisted = new UnlistedTitles(),
    ) {}

    /**
     * A failure as the number a lane's counts carry it in, because those counts are numbers: its
     * place among the cases counted from one, or 0 for a pass that ran to its end.
     */
    public static function endedByCount(?MetadataProviderFailure $endedBy): int
    {
        $index = $endedBy === null ? false : array_search($endedBy, MetadataProviderFailure::cases(), true);

        return $index === false ? 0 : $index + 1;
    }

    /**
     * The outcome of an enrichment lane, from the counts its closing summary reports. A media
     * manager lane reports `updated`, `unchanged`, `failed`, and what {@see UnlistedTitles::toCounts()} gives,
     * and a media server lane reports `titles` and `pagesFailed`. See `EnrichmentLaneRunner`.
     *
     * @param array<string, int> $counts
     */
    public static function fromLaneCounts(ScanPhase $phase, array $counts): self
    {
        if ($phase->metadataProviderType() !== null) {
            $checked = MetadataProviderSyncStats::checkedTitles(
                $counts['titles'] ?? PHP_INT_MAX,
                $counts['fetched'] ?? 0,
                $counts['unchanged'] ?? 0,
                $counts['withoutId'] ?? 0,
                $counts['failed'] ?? 0,
                $counts['refused'] ?? 0,
            );

            $endedBy = MetadataProviderFailure::cases()[($counts['endedBy'] ?? 0) - 1] ?? null;

            return new self($phase, $checked, $counts['failed'] ?? 0, $counts['changed'] ?? 0, $endedBy);
        }
        if ($phase->mediaManagerType() === null) {
            return new self($phase, $counts['titles'] ?? 0, unreadPages: $counts['pagesFailed'] ?? 0);
        }

        $updated = $counts['updated'] ?? 0;

        return new self($phase, $updated + ($counts['unchanged'] ?? 0), $counts['failed'] ?? 0, $updated, unlisted: UnlistedTitles::fromCounts($counts));
    }

    /** This outcome with another pass of the same phase added to it. */
    public function plus(self $other): self
    {
        return new self(
            $this->phase,
            $this->refreshed + $other->refreshed,
            $this->failed + $other->failed,
            $this->changed === null && $other->changed === null
                ? null
                : ($this->changed ?? 0) + ($other->changed ?? 0),
            $this->endedBy ?? $other->endedBy,
            $this->unreadPages + $other->unreadPages,
            (new UnlistedTitles())->absorb($this->unlisted)->absorb($other->unlisted),
        );
    }

    /** Whether the phase touched anything in its scope, a title its media manager does not have included. */
    public function touchedAnything(): bool
    {
        return $this->refreshed > 0 || $this->failed > 0 || $this->unreadPages > 0 || $this->unlisted->total() > 0;
    }
}
