<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

/**
 * The decision to run a scan's enrichment in parallel, the shape each lane runs in, and the
 * partitioned scope that decision produced. See docs/LIBRARY_SCAN_CONTRACT.md "Running
 * phases in parallel".
 *
 * It is split out from the coordinator so the activation predicate is a pure function of the
 * scan's shape. Gates, plan membership, the pending mediainfo count and the user's setting go
 * in, and a decision plus the lane shapes and scopes come out, leaving the coordinator to
 * execute it.
 *
 * `deferredMusicTitlePaths` is the correctness boundary, and it is not the album-kind titles.
 * An album waits when this scan is still going to read its files, because only such an album
 * has unsettled inputs: the album artist ids of its files, which Lidarr resolver tier T2 reads,
 * may not exist yet, and `MusicTagIdentityRefiner` may still re-link its entries during a media-server
 * track attach. An album that owns no pending file had its tags read by an earlier scan and
 * nothing this scan does moves them, so it is as safe to enrich in wave 1 as video.
 *
 * That narrowing is what keeps the everyday scan fast, because on a scan where three albums
 * arrived, three titles wait and the rest ride wave 1. The wholesale hold survives as the
 * rule's worst case, since on a clean-database population every file is pending and every
 * album defers.
 *
 * A premature Lidarr "no match" is persisted as an absence row that suppresses the recovery
 * sweep for that title permanently, so the deferred set is a hard boundary rather than a
 * tuning knob.
 */
final readonly class ParallelEnrichmentPlan
{
    /**
     * @param list<string> $laneTitlePaths Scope the lanes enrich in wave 1. Title paths on a
     *        quick shape (the changed-title ledger minus the deferred set); ignored by a
     *        force shape, which is scoped by the scan's directories instead.
     * @param list<string> $deferredMusicTitlePaths Albums held for wave 2.
     * @param list<int> $deferredMusicTitleIds The same albums as ids. A force-shape Lidarr
     *        lane skips these in its artist walk, which is what keeps a verdict off them.
     * @param list<EnrichmentLane> $lanes Lanes worth spawning for this scan, one per provider.
     * @param bool $servarrForce Media-manager lanes run the force variant over the scan directories.
     * @param bool $mediaServerForce Media-server lanes run the force variant.
     * @param bool $fullMediaServerWalk Deep tier, carried to the media-server lanes only.
     * @param bool $preferBulkServarrLookup Parent-computed; the force media-manager variant's flag.
     * @param array<string, string> $providerPasses Each metadata provider lane's pass kind, keyed by its type.
     * @param bool $recheck Deep Scan & Update's recheck, carried to the metadata provider lanes only.
     */
    private function __construct(
        public bool  $enabled,
        public string $reason,
        public array $laneTitlePaths,
        public array $deferredMusicTitlePaths,
        public array $deferredMusicTitleIds,
        public array $lanes,
        public bool  $servarrForce = false,
        public bool  $mediaServerForce = false,
        public bool  $fullMediaServerWalk = false,
        public bool  $preferBulkServarrLookup = false,
        public array $providerPasses = [],
        public bool  $recheck = false,
    ) {}

    /**
     * @param list<string> $laneTitlePaths
     * @param list<string> $deferredMusicTitlePaths
     * @param list<int> $deferredMusicTitleIds
     * @param list<EnrichmentLane> $lanes
     * @param array<string, string> $providerPasses
     */
    public static function parallel(
        array $laneTitlePaths,
        array $deferredMusicTitlePaths,
        array $deferredMusicTitleIds,
        array $lanes,
        bool  $servarrForce = false,
        bool  $mediaServerForce = false,
        bool  $fullMediaServerWalk = false,
        bool  $preferBulkServarrLookup = false,
        array $providerPasses = [],
        bool  $recheck = false,
    ): self {
        return new self(
            true,
            '',
            $laneTitlePaths,
            $deferredMusicTitlePaths,
            $deferredMusicTitleIds,
            $lanes,
            $servarrForce,
            $mediaServerForce,
            $fullMediaServerWalk,
            $preferBulkServarrLookup,
            $providerPasses,
            $recheck,
        );
    }

    /** @param list<string> $allTitlePaths */
    public static function sequential(string $reason, array $allTitlePaths = []): self
    {
        return new self(false, $reason, $allTitlePaths, [], [], []);
    }

    /**
     * Whether any album is held back, which is what both the media-server lanes' section
     * filter and wave 2's music pass ask.
     */
    public function hasDeferredMusic(): bool
    {
        return $this->deferredMusicTitlePaths !== [] || $this->deferredMusicTitleIds !== [];
    }
}
