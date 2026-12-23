<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionScanWeights;
use App\MetadataProvider\Models\MetadataProviderPassKind;

/**
 * The phase signature of one scan: which {@see ScanPhase}s a given {@see ScanGates}
 * combination executes, and how the 0 to 100 progress band divides between them.
 *
 * It is the single authority for scan percent arithmetic. A hard-coded band, where reconcile
 * occupies 20 to 95 percent, freezes a plain scan at 95 percent for the whole mediainfo,
 * Servarr and Plex tail, and freezes a scan type that does not reconcile at 20 percent for
 * its whole run, because nothing moves the bar.
 *
 * A plan applies a calibration for the requested scan type, drops unavailable providers, then
 * normalizes across only the phases it contains, so every scan type spends the full band on
 * the work it does.
 */
final readonly class ScanPlan
{
    /**
     * The three tail phases' percent of the band in every scan shape, which no calibration
     * overrides. Each is short once its query is indexed, and an hour when it is not, which a
     * weight cannot predict. Their stage rows say what they are doing, and the bar gives them
     * a sliver. A share of the band rather than a weight keeps the sliver one size whether
     * the rest of the plan weighs 6 or 100.
     */
    public const int COMPANIONS_PERCENT = 2;

    public const int UNLISTED_PERCENT = 1;

    public const int MERGE_PERCENT = 2;

    /** @var list<ScanPhase> Phases this scan will run, in execution order. */
    public array $phases;

    /**
     * Whether the scan's bar is spent by the time its steps take rather than by these weights,
     * which a scan that walks the files spends once its walk returns, unless it re-reads every
     * file's media info. See {@see \App\Library\Scanner\ScanProgressReporter} and
     * {@see percentForTimeShare()}.
     */
    public bool $spendsByTime;

    /**
     * The phases whose pass reads every title in scope rather than what the walk changed,
     * keyed by phase value: the media managers and media servers a force gate names, and each
     * metadata provider whose pass asks about every title, as a deep scan's does. Any other
     * provider pass fetches only the titles due, whatever its kind counts. See {@see forces()}.
     *
     * @var array<string, true>
     */
    private array $forced;

    /** @var array<string, int> */
    private array $weights;

    /** @var array<string, int> The calibrated weights before the tail shares, which {@see without()} rescales. */
    private array $calibratedWeights;

    private int $totalWeight;

    /**
     * @param list<ScanPhase> $phases
     * @param array<string, int> $weights
     * @param array<string, true> $forced
     */
    private function __construct(array $phases, array $weights, bool $spendsByTime = false, array $forced = [])
    {
        $this->phases = $phases;
        $this->spendsByTime = $spendsByTime && $phases !== [];
        $this->forced = array_intersect_key($forced, array_flip(array_map(static fn(ScanPhase $phase): string => $phase->value, $phases)));
        $this->calibratedWeights = $weights;
        $this->weights = self::withTailShares($phases, $weights);
        $weight = 0;
        foreach ($phases as $phase) {
            $weight += $this->weightOf($phase);
        }
        $this->totalWeight = $weight;
    }

    /**
     * The weights with every other phase scaled by 100 and each tail phase sized to its
     * percent of the band, {@see ScanPhase::tailPercent()}.
     *
     * @param list<ScanPhase> $phases
     * @param array<string, int> $weights
     * @return array<string, int>
     */
    private static function withTailShares(array $phases, array $weights): array
    {
        $rest = 0;
        $tailPercent = 0;
        foreach ($phases as $phase) {
            $percent = $phase->tailPercent();
            if ($percent === null) {
                $rest += 100 * max(1, $weights[$phase->value] ?? $phase->weight());
            } else {
                $tailPercent += $percent;
            }
        }

        $resolved = [];
        foreach ($phases as $phase) {
            $percent = $phase->tailPercent();
            $resolved[$phase->value] = $percent === null
                ? 100 * max(1, $weights[$phase->value] ?? $phase->weight())
                : ($rest === 0 ? $percent : max(1, intdiv($rest * $percent, 100 - $tailPercent)));
        }

        return $resolved;
    }

    /**
     * Derives the plan from the gates and connected-provider availability.
     *
     * It mirrors what {@see \App\Library\Scanner\LibraryScanner::scan()} and
     * {@see \App\Library\Scanner\ScanEnrichmentRunner::run()} do, including the force
     * and populate mutual exclusion, where a force gate subsumes its populate counterpart and
     * the phase runs once.
     *
     * `$usableConnectionTypes` is required, so no caller can claim six providers by omission.
     * A default of null would mean assuming every provider exists, and a caller that forgot
     * the argument would get a plan naming Plex, Jellyfin, Emby and Servarr on an install with
     * none of them, which the task monitor renders as the scan's checklist. A caller with
     * nothing to declare says so with `[]`. Feed it
     * {@see \App\Config\Registry\ProviderAvailability::connectionTypes()}.
     *
     * The connection phases come from the catalog through {@see ScanPhase}, one per media
     * manager, media server and metadata provider type, so a new type gets its phase with no
     * edit here.
     *
     * @param list<string> $usableConnectionTypes `connections.type` values this install can reach
     * @param bool $readsNfo whether a library path reads its NFO files
     */
    public static function fromGates(ScanGates $gates, array $usableConnectionTypes, bool $readsNfo = false): self
    {
        $enabled = self::enabledTypeSet($usableConnectionTypes);

        $phases = [];
        if ($gates->reconcileFiles) {
            $phases[] = ScanPhase::reconcile();
            // The companion pass runs after every reconcile, over the changed-title ledger.
            $phases[] = ScanPhase::companions();
        }
        // Every walk finds the NFO files that are new or changed.
        if ($readsNfo && ($gates->reconcileFiles || $gates->forceReadNfo)) {
            $phases[] = ScanPhase::nfo();
        }
        if ($gates->forcePopulateMediaInfo || $gates->shouldPopulateMediaInfo()) {
            $phases[] = ScanPhase::mediaInfo();
        }
        // One phase per media-manager type with a usable connection, so an install with Sonarr
        // and Radarr and no Lidarr reports two rows and no third.
        if ($gates->forcePopulateServarr || $gates->shouldPopulateServarr()) {
            foreach (ScanPhase::mediaManagers() as $managerPhase) {
                $managerType = $managerPhase->mediaManagerType();
                if ($managerType !== null && isset($enabled[$managerType])) {
                    $phases[] = $managerPhase;
                }
            }
        }
        // A plain scan's gap fill covers every media server, and a force pass only the types
        // it names.
        foreach (ScanPhase::mediaServers() as $serverPhase) {
            $serverType = $serverPhase->mediaServerType();
            if ($serverType !== null && isset($enabled[$serverType])
                && ($gates->forcesMediaServer($serverType) || $gates->shouldPopulatePlex())) {
                $phases[] = $serverPhase;
            }
        }
        // The check of what those reads did not list walks the files the reconcile changed, so
        // it follows a reconcile and any media manager or server.
        foreach ($gates->reconcileFiles ? $phases : [] as $planned) {
            if ($planned->isLaneable()) {
                $phases[] = ScanPhase::unlisted();
                break;
            }
        }
        // A metadata provider runs whatever pass the gates give its type.
        foreach (ScanPhase::metadataProviders() as $providerPhase) {
            $providerType = $providerPhase->metadataProviderType();
            if ($providerType !== null && isset($enabled[$providerType]) && $gates->metadataProviderPass($providerType) !== null) {
                $phases[] = $providerPhase;
            }
        }
        // Every scan that reaches enrichment ends with the canonical merge.
        if ($phases !== []) {
            $phases[] = ScanPhase::merge();
        }

        return new self($phases, self::calibratedWeights($gates), self::spendsByTimeFor($gates), self::forcedPhases($gates, $phases));
    }

    /**
     * The phases of `$phases` whose pass reads every title in scope, keyed by phase value.
     *
     * @param list<ScanPhase> $phases
     * @return array<string, true>
     */
    private static function forcedPhases(ScanGates $gates, array $phases): array
    {
        $forced = [];
        foreach ($phases as $phase) {
            $server = $phase->mediaServerType();
            $provider = $phase->metadataProviderType();
            $reads = match (true) {
                $phase->mediaManagerType() !== null => $gates->forcePopulateServarr,
                $server !== null => $gates->forcesMediaServer($server),
                $provider !== null => $gates->metadataProviderPass($provider) === MetadataProviderPassKind::Every,
                default => false,
            };
            if ($reads) {
                $forced[$phase->value] = true;
            }
        }

        return $forced;
    }

    /**
     * Whether the phase's pass reads every title in scope, as Scan & Update's and a deep scan's
     * media managers and media servers do, and a deep scan's metadata providers.
     */
    public function forces(ScanPhase $phase): bool
    {
        return isset($this->forced[$phase->value]);
    }

    /** Whether any phase's pass reads every title in scope. */
    public function forcesAny(): bool
    {
        return $this->forced !== [];
    }

    /**
     * This plan without `$leftOut`, with the band divided again over what remains. The unlisted
     * check goes too when no media manager or media server phase remains, as
     * {@see fromGates()} would leave it out.
     *
     * @param list<ScanPhase> $leftOut
     */
    public function without(array $leftOut): self
    {
        $phases = array_values(array_filter(
            $this->phases,
            static fn(ScanPhase $phase): bool => !in_array($phase, $leftOut, true),
        ));
        $laneable = array_filter($phases, static fn(ScanPhase $phase): bool => $phase->isLaneable());
        if ($laneable === []) {
            $phases = array_values(array_filter($phases, static fn(ScanPhase $phase): bool => $phase !== ScanPhase::unlisted()));
        }

        return new self($phases, $this->calibratedWeights, $this->spendsByTime, $this->forced);
    }

    public function includes(ScanPhase $phase): bool
    {
        return in_array($phase, $this->phases, true);
    }

    public function isEmpty(): bool
    {
        return $this->phases === [];
    }

    /** 1-based position of a phase in this plan, or 0 when it is not part of it. */
    public function positionOf(ScanPhase $phase): int
    {
        foreach ($this->phases as $index => $candidate) {
            if ($candidate === $phase) {
                return $index + 1;
            }
        }
        return 0;
    }

    public function phaseCount(): int
    {
        return count($this->phases);
    }

    /** The percent at which a phase begins, with its share of the band not yet earned. */
    public function startPercentOf(ScanPhase $phase): int
    {
        return $this->percentFor($phase, 0, 0);
    }

    /** Percent at which a phase is fully done. */
    public function endPercentOf(ScanPhase $phase): int
    {
        return $this->percentFor($phase, 1, 1);
    }

    /**
     * The overall scan percent while `$done` of `$total` units of `$phase` are complete.
     *
     * A `$total` of 0 means the phase's size is unknown, and the phase then contributes
     * nothing beyond its start boundary, so the bar holds at the boundary rather than
     * inventing movement. A phase outside the plan reports 0.
     *
     * It is capped at 99 while any work remains, because 100 belongs to the task lifecycle's
     * terminal event rather than to a phase.
     */
    public function percentFor(ScanPhase $phase, int $done, int $total): int
    {
        return $this->percentForUnits($phase, (float) $done, $total);
    }

    /**
     * The same arithmetic with a fractional unit count, where `$done` may sit between two
     * whole units.
     *
     * A phase whose unit is coarse spends real time inside one of them, because a media-server
     * phase counts libraries and one music library is about 593 paged requests. Whole units
     * cannot express a position half way through a library, and the measured consequence was a
     * bar that did not move for 31 minutes on Jellyfin and 56 on Emby while the line above it
     * ticked over. See {@see \App\Core\Progress\WorkProgressListener::note()}.
     *
     * The caller stays responsible for monotonicity, because this is arithmetic and computes a
     * smaller percent from a smaller `$done`.
     */
    public function percentForUnits(ScanPhase $phase, float $done, int $total): int
    {
        if ($this->totalWeight <= 0 || !$this->includes($phase)) {
            return 0;
        }

        $earned = 0;
        foreach ($this->phases as $candidate) {
            if ($candidate === $phase) {
                break;
            }
            $earned += $this->weightOf($candidate);
        }

        $fraction = 0.0;
        if ($total > 0) {
            $fraction = min(1.0, max(0.0, $done / $total));
        }

        $percent = (int) round((($earned + ($this->weightOf($phase) * $fraction)) / $this->totalWeight) * 100);

        return max(0, min($this->isFinalPhaseComplete($phase, $fraction) ? 100 : 99, $percent));
    }

    /**
     * The overall percent while a scan spent by time has earned `$share` of its predicted time,
     * from 0 to 1. It reaches 100 only when `$complete` says the plan's last phase ended.
     */
    public function percentForTimeShare(float $share, bool $complete): int
    {
        $percent = (int) round(min(1.0, max(0.0, $share)) * 100);

        return $complete ? 100 : max(0, min(99, $percent));
    }

    /**
     * The highest share of its predicted time a scan spent by time may show while the step at
     * `$reached`, counted from 1, is the furthest it has begun, from 0 to 1. Each step still to
     * come keeps {@see SettingsRegistry::SCAN_STEP_RESERVE_PERCENT} of the bar, so a step that
     * runs far past its estimate leaves each later step its own part of the bar rather than all
     * of them inside the last percent. A Library Scan of the sixth purge read 99 percent for an
     * hour of media server reads at step 8 of 13.
     */
    public function timeShareCeiling(int $reached): float
    {
        $after = max(0, count($this->phases) - max(1, $reached));

        return max(0.0, 99 - SettingsRegistry::SCAN_STEP_RESERVE_PERCENT * $after) / 100;
    }

    /**
     * Whether the given position is the plan's last phase and it just reported completion,
     * which is the one case where phase arithmetic reaches 100 rather than being held at
     * 99.
     */
    private function isFinalPhaseComplete(ScanPhase $phase, float $fraction): bool
    {
        $last = $this->phases[count($this->phases) - 1] ?? null;
        return $last === $phase && $fraction >= 1.0;
    }

    /**
     * The overall percent while a concurrent group has spent `$share` of its time, from 0 to 1.
     *
     * The group's members own one band together, the sum of their weights, and the caller
     * decides how far through it the group is, because the members' time overlaps and only the
     * caller knows which of them is the long pole. See
     * {@see \App\Library\Scanner\ScanProgressReporter}. It reaches 100 only when the share
     * is whole and the group ends the plan.
     *
     * @param list<ScanPhase> $group Concurrent phases (plan order is applied here).
     */
    public function percentForGroupShare(array $group, float $share): int
    {
        $members = $this->orderedMembers($group);
        if ($this->totalWeight <= 0 || $members === []) {
            return 0;
        }

        $first = $members[0];
        $earned = 0;
        foreach ($this->phases as $candidate) {
            if ($candidate === $first) {
                break;
            }
            $earned += $this->weightOf($candidate);
        }
        $band = 0;
        foreach ($members as $member) {
            $band += $this->weightOf($member);
        }

        $share = min(1.0, max(0.0, $share));
        $percent = (int) round((($earned + $band * $share) / $this->totalWeight) * 100);
        $reachesEnd = $share >= 1.0 && ($this->phases[count($this->phases) - 1] ?? null) === $members[count($members) - 1];

        return max(0, min($reachesEnd ? 100 : 99, $percent));
    }

    /**
     * The phases of the concurrent enrichment group: media info and the phases that run as
     * lanes beside it.
     *
     * Reconcile and the companion pass finish before enrichment begins, so neither is a
     * member. A member nobody advances holds fraction 0, and on a plain scan the two carry most
     * of the band, so including them would rewind the bar to single digits and cap it there for
     * the whole group. Excluded, {@see percentForGroupShare()} counts them as earned.
     *
     * The unlisted-file check, the metadata providers and the merge run after the group closes,
     * as phases of their own. Kept in the group, their work showed under the last lane's name,
     * which is how a 3 hour check read as Emby for its whole length.
     *
     * @return list<ScanPhase>
     */
    public function enrichmentPhases(): array
    {
        return array_values(array_filter(
            $this->phases,
            static fn(ScanPhase $phase): bool => $phase === ScanPhase::mediaInfo() || $phase->isLaneable(),
        ));
    }

    /**
     * The plan's own ordering of the given phases, dropping anything it does not run, because
     * percent arithmetic does not depend on the order a caller listed its lanes in.
     *
     * @param list<ScanPhase> $group
     * @return list<ScanPhase>
     */
    public function orderedMembers(array $group): array
    {
        $members = [];
        foreach ($this->phases as $candidate) {
            if (in_array($candidate, $group, true)) {
                $members[] = $candidate;
            }
        }
        return $members;
    }

    private function weightOf(ScanPhase $phase): int
    {
        return max(1, $this->weights[$phase->value] ?? $phase->weight());
    }

    /**
     * The calibrations are specific to the task shape. Production measured an ordinary Scan &
     * Update at 92 s reconcile, 4 s MediaInfo, 4,561 s Servarr and 2,329 s media servers. A
     * plain delta scan is the opposite, because its remote phases cover only the changed-title
     * ledger and reconciliation dominates. A deep scan reserves most of the band for the
     * unconditional Jellyfin and Emby walks.
     *
     * Reconcile and mediainfo are calibrated here. Each connection phase takes its number for
     * the shape from its type's {@see ConnectionScanWeights}. The media managers' numbers split
     * one production Scan & Update's shares, Sonarr 18, Radarr 38 and Lidarr 56 of 112 minutes.
     *
     * @return array<string, int>
     */
    private static function calibratedWeights(ScanGates $gates): array
    {
        if ($gates->forcePopulateMediaInfo) {
            return [
                ScanPhase::mediaInfo()->value => 80,
                ...self::connectionWeights(static fn(ConnectionScanWeights $weights): int => $weights->rereadMediaInfo),
            ];
        }

        // These weights, and the two shapes' below, hold only until the walk returns. From then the
        // reporter spends the bar by time, its forced passes sized by every title in scope.
        if ($gates->fullMediaServerWalk && $gates->reconcileFiles) {
            return [
                ScanPhase::reconcile()->value => 1,
                ScanPhase::mediaInfo()->value => 1,
                ...self::connectionWeights(static fn(ConnectionScanWeights $weights): int => $weights->deepUpdate),
            ];
        }

        if ($gates->forcePopulateServarr && $gates->reconcileFiles) {
            return [
                ScanPhase::reconcile()->value => 2,
                ScanPhase::mediaInfo()->value => 1,
                ...self::connectionWeights(static fn(ConnectionScanWeights $weights): int => $weights->update),
            ];
        }

        if ($gates->reconcileFiles) {
            // These weights hold only until the walk returns. From then the reporter spends the
            // bar by the time each step is predicted to take, from the walk's own files and
            // titles. See ScanProgressReporter::sizeWalk() and the scan steps it sizes.
            //
            // Each weight is the time the phase added to a large library's first scan of 138,000
            // files: reconcile about 1 h 4 min, media info about 1 h 33 min and wave 2 about 20 min.
            return [
                ScanPhase::reconcile()->value => 36,
                ScanPhase::mediaInfo()->value => 50,
                ...self::connectionWeights(static fn(ConnectionScanWeights $weights): int => $weights->plainScan),
            ];
        }

        $weights = [];
        foreach (ScanPhase::ordered() as $phase) {
            $weights[$phase->value] = $phase->weight();
        }
        return $weights;
    }

    /**
     * Whether the gates make a scan whose bar is spent by time: a walk, as a plain scan,
     * Scan & Update, and a deep scan make, that does not re-read every file's media info. A
     * plain scan's costs are the ones a large library's first scans measured, and a forced pass's
     * are its type's cost per title or file in scope.
     */
    private static function spendsByTimeFor(ScanGates $gates): bool
    {
        return $gates->reconcileFiles && !$gates->forcePopulateMediaInfo;
    }

    /**
     * Each connection phase's weight in one shape, keyed by phase value.
     *
     * @param \Closure(ConnectionScanWeights): int $inShape
     * @return array<string, int>
     */
    private static function connectionWeights(\Closure $inShape): array
    {
        $weights = [];
        foreach ([...ScanPhase::mediaManagers(), ...ScanPhase::mediaServers(), ...ScanPhase::metadataProviders()] as $phase) {
            $weights[$phase->value] = $inShape($phase->scanWeights());
        }

        return $weights;
    }

    /**
     * The declared types as a lookup set. An empty list means no remote provider is reachable
     * and yields a plan of local phases rather than the whole catalog.
     *
     * @param list<string> $types
     * @return array<string, true>
     */
    private static function enabledTypeSet(array $types): array
    {
        $enabled = [];
        foreach ($types as $type) {
            $normalized = strtolower(trim($type));
            if ($normalized !== '') {
                $enabled[$normalized] = true;
            }
        }
        return $enabled;
    }
}
