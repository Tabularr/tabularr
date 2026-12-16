<?php

declare(strict_types=1);

namespace App\Library\Models;

use App\Library\ValueObjects\ScanPhase;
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
 * `$notListed` counts the titles each media manager answered that it does not have, by the
 * connection's name, which are no failures, and `$listsNothing` names the connections that have none
 * of the titles they were asked about, as one with a wrong path mapping answers.
 */
final readonly class EnrichmentOutcome
{
    /** What a lane's counts name the titles a connection does not have by, before the connection's name. */
    private const string NOT_LISTED = 'notListed:';

    /** What a lane's counts name a connection by that has none of its titles, before its name. */
    private const string LISTS_NOTHING = 'listsNothing:';

    /**
     * @param array<array-key, int> $notListed
     * @param array<array-key, true> $listsNothing
     */
    public function __construct(
        public ScanPhase $phase,
        public int       $refreshed,
        public int       $failed = 0,
        public ?int      $changed = null,
        public ?MetadataProviderFailure $endedBy = null,
        public int       $unreadPages = 0,
        public array     $notListed = [],
        public array     $listsNothing = [],
    ) {}

    /**
     * What this outcome says of each connection as a lane's counts carry it, because those counts
     * are numbers by name, see {@see fromLaneCounts()}.
     *
     * @return array<string, int>
     */
    public function connectionCounts(): array
    {
        $counts = [];
        foreach ($this->notListed as $connection => $count) {
            $counts[self::NOT_LISTED . $connection] = $count;
        }
        foreach (array_keys($this->listsNothing) as $connection) {
            $counts[self::LISTS_NOTHING . $connection] = 1;
        }

        return $counts;
    }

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
     * manager lane reports `updated`, `unchanged`, `failed`, and what {@see connectionCounts()} gives,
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
        $notListed = [];
        $listsNothing = [];
        foreach ($counts as $name => $count) {
            if (str_starts_with($name, self::NOT_LISTED)) {
                $notListed[substr($name, strlen(self::NOT_LISTED))] = $count;
            } elseif (str_starts_with($name, self::LISTS_NOTHING)) {
                $listsNothing[substr($name, strlen(self::LISTS_NOTHING))] = true;
            }
        }

        return new self($phase, $updated + ($counts['unchanged'] ?? 0), $counts['failed'] ?? 0, $updated, notListed: $notListed, listsNothing: $listsNothing);
    }

    /** This outcome with another pass of the same phase added to it. */
    public function plus(self $other): self
    {
        $notListed = $this->notListed;
        foreach ($other->notListed as $connection => $count) {
            $notListed[$connection] = ($notListed[$connection] ?? 0) + $count;
        }

        return new self(
            $this->phase,
            $this->refreshed + $other->refreshed,
            $this->failed + $other->failed,
            $this->changed === null && $other->changed === null
                ? null
                : ($this->changed ?? 0) + ($other->changed ?? 0),
            $this->endedBy ?? $other->endedBy,
            $this->unreadPages + $other->unreadPages,
            $notListed,
            $this->listsNothing + $other->listsNothing,
        );
    }

    /** How many titles a media manager answered that it does not have, over every connection. */
    public function countNotListed(): int
    {
        return array_sum($this->notListed);
    }

    /** Whether the phase touched anything in its scope, a title its media manager does not have included. */
    public function touchedAnything(): bool
    {
        return $this->refreshed > 0 || $this->failed > 0 || $this->unreadPages > 0 || $this->notListed !== [];
    }
}
