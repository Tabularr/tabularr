<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\ChangedRows;
use App\Library\Merge\DeferredMerge;
use App\Library\Models\EnrichmentOutcome;
use App\MetadataProvider\MetadataProviderScanPhases;
use App\MetadataProvider\MetadataProviderSyncContext;
use App\MetadataProvider\MetadataProviderTitleSync;
use App\MetadataProvider\Models\MetadataProviderPassKind;

/**
 * One metadata provider's lane: its pass over the scan's titles, worked in rounds as the scan's
 * sources answer. See docs/LIBRARY_SCAN_CONTRACT.md "Metadata providers".
 *
 * The first round fetches what is already anchored: a title whose ids are stored, or that a
 * person, its folder's token, or its NFO file anchors. Each later round works the titles a
 * round left and those whose anchor inputs changed since a round worked them, so a title a
 * source names goes once the sources covering it have answered, and a title whose anchor a
 * source moved is fetched again. The parent says through the {@see LaneInbox} when a source
 * answered, which titles it found since, and when every source has answered. The last round
 * then searches for the titles no source names.
 *
 * The scope, the owed list, the merge, and the provider's throttle are the sequential phase's.
 * The lane writes satellite rows and merges nothing, as every lane does.
 *
 * A lane that has worked a round and has nothing in its inbox saves its rounds and passes in
 * {@see ProviderLaneStateRepository} and ends its process, because the wait for the media managers
 * and media servers can last hours and gives the lane nothing to do, and PHP keeps the peak of a
 * round's memory until its process ends. The parent starts the lane again when it has something to
 * tell it, and the new process reads the state back and carries on as the lane would have. A new
 * process's request throttle starts empty, which lets at most one batch go sooner than it would
 * have, because the lane ended at least a process start before. A lane the scan gave no state key,
 * or whose state cannot be saved, waits in its process as before and gives back the memory a
 * round used before it waits.
 */
class MetadataProviderLaneRunner
{
    public function __construct(
        private readonly ProviderAvailability $availability,
        private readonly MetadataProviderTitleSync $sync,
        private readonly MetadataProviderScanPhases $phases,
        private readonly MonotonicClock $monotonicClock,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MemoryReclaimer $memoryReclaimer,
        private readonly ProviderLaneStateRepository $states,
    ) {}

    /**
     * Works the lane's pass until the parent says every source has answered, or the scan stops,
     * or the lane has nothing due and ends its process to wait.
     *
     * A lane with a state key saves its state and returns null when it has worked its round and
     * its inbox holds nothing, after it wrote the line that tells the parent so. The parent starts
     * it again as pass 2, 3, and so on when it has something to tell it, and that process reads
     * the state back and carries on. A later pass whose state is missing treats every title of its
     * scope as due and owes each one to the final merge, so a lost row costs time and never a
     * title.
     *
     * @param int $pass Which start of the lane this is, 1 for the scan's own.
     * @return array<string, int>|null The counts the parent folds into the scan's record, or null
     *         when the lane ended its process to wait.
     */
    public function run(LaneScope $scope, LaneProgressWriter $writer, LaneAbortWatch $abort, LaneInbox $inbox, DeferredMerge $deferredMerge, ChangedRows $changedRows, int $pass = 1): ?array
    {
        $type = $scope->lane->phase()->metadataProviderType() ?? '';
        $kind = MetadataProviderPassKind::tryFrom($scope->providerPass);
        $connections = $kind === null ? [] : $this->availability->usableConnections($type);
        if ($kind === null || $connections === []) {
            $writer->endPhase('no connection');

            return ['titles' => 0];
        }
        $forceFetch = $kind === MetadataProviderPassKind::Every;

        $resumed = $pass > 1 ? $this->resume($scope, $connections, $abort) : null;
        $owesScope = false;
        if ($resumed !== null) {
            ['passes' => $passes, 'rounds' => $rounds, 'inbox' => $inbox] = $resumed;
        } else {
            if ($pass > 1) {
                // The scan deletes a lane's state only when the scan ends, so this is a lost row.
                $this->logger->warning(LogText::name($scope->lane->label()) . ' lane: its saved rounds are missing, so it works every title of its scope again.', LogChannel::SCAN_ENRICH_LANE);
                $owesScope = true;
            }
            ['scope' => $titleIds, 'found' => $found, 'wholeLibrary' => $wholeLibrary, 'inside' => $inside] = $this->phases->scopeOf($kind, $scope->fence()->select($scope->titlePaths), $scope->fence());

            /** @var list<MetadataProviderSyncContext> $passes */
            $passes = [];
            foreach ($connections as $connection) {
                $opened = $this->sync->openRounds($connection, $found, $wholeLibrary, $inside, $scope->recheck, !$forceFetch);
                if ($opened instanceof MetadataProviderSyncContext) {
                    // A canceled scan ends the round at its next chunk, and its owed rows wait.
                    $opened->pass->stopWhen($abort->aborted(...));
                    $passes[] = $opened;
                } else {
                    $opened->log($this->resultHandler, __METHOD__);
                }
            }
            if ($passes === []) {
                $writer->endPhase('no connection');

                return ['titles' => 0];
            }

            $rounds = new MetadataProviderLaneRounds($titleIds);
            $this->round($passes, $rounds, $rounds->takeAll(), false, true, $forceFetch, $abort, $writer);
        }
        $lastSweepAt = $this->monotonicClock->now();
        $sourcesAnswered = false;
        // A round was worked since the lane last gave its memory back.
        $worked = true;
        // The scan starts a lane again to tell it something, so the lane reads what moved at once.
        $sweepNow = $resumed !== null;
        while (!$sourcesAnswered && !$abort->aborted()) {
            $sweep = $sweepNow;
            $sweepNow = false;
            foreach ($inbox->read() as $event) {
                match ($event['type']) {
                    LaneInbox::TITLES => $this->addTitles($passes, $rounds, $event['paths']),
                    LaneInbox::DONE => $sourcesAnswered = true,
                    default => null,
                };
                $sweep = true;
            }
            if (!$sweep && $this->end($scope, $passes, $rounds, $inbox, $writer)) {
                return null;
            }
            if (!$sweep && ($this->monotonicClock->now() - $lastSweepAt) < SettingsRegistry::SCAN_PROVIDER_LANE_SWEEP_SECONDS) {
                if ($worked) {
                    $this->giveBackMemory();
                    $worked = false;
                }
                $abort->note('waiting for the media managers and media servers');
                usleep(SettingsRegistry::SCAN_LANE_POLL_INTERVAL_MICROSECONDS);
                continue;
            }
            $lastSweepAt = $this->monotonicClock->now();
            $due = $rounds->due($this->sync->anchorDigests($passes[0], $rounds->titleIds()));
            // The last round takes the owed list again, for a title of it an earlier round held.
            if ($due !== [] || $sourcesAnswered) {
                $this->round($passes, $rounds, $due, $sourcesAnswered, $sourcesAnswered, $forceFetch, $abort, $writer);
                $worked = true;
            }
        }
        if ($abort->aborted()) {
            // The titles the scan told the lane about before it stopped are owed, though not fetched.
            foreach ($inbox->read() as $event) {
                if ($event['type'] === LaneInbox::TITLES) {
                    $this->addTitles($passes, $rounds, $event['paths']);
                }
            }
        }
        if ($owesScope) {
            // The process whose rows were lost wrote titles this one cannot name, so the final merge covers the whole scope.
            $deferredMerge->owe($rounds->titleIds());
        }

        return $this->close($passes, $writer, $abort, $forceFetch, $deferredMerge, $changedRows);
    }

    /**
     * Saves the lane's state and writes the line that tells the parent the lane ends its process
     * to wait, so it holds no memory until the scan has something to tell it. It returns false,
     * and the lane waits in its process as it does without a state key, when the scan gave the
     * lane no key, the state cannot be saved, or the line cannot be written. A saved state whose
     * line was lost is written over at the lane's next end or deleted when the scan ends.
     *
     * @param list<MetadataProviderSyncContext> $passes
     */
    private function end(LaneScope $scope, array $passes, MetadataProviderLaneRounds $rounds, LaneInbox $inbox, LaneProgressWriter $writer): bool
    {
        if ($scope->stateKey === '') {
            return false;
        }
        $state = [
            'rounds' => $rounds->toSaved(),
            'passes' => array_map(static fn(MetadataProviderSyncContext $pass): array => $pass->toSaved(), $passes),
            'inbox' => $inbox->position(),
        ];
        // The mark is read without starting a program, because a lane can end many times in a scan.
        $owner = ProcessIdentity::of($scope->parentPid, ProcessUtils::startMarkOf(...));
        $saved = $this->states->save($scope->stateKey, $scope->lane->value, $owner, $state)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return false;
        }
        if (!$writer->ended($inbox->position())) {
            return false;
        }
        $this->logger->verbose(sprintf(
            '%s lane has nothing due and ends its process until the scan has something to tell it, with %s in its scope and %s left for a later round.',
            LogText::name($scope->lane->label()),
            CountFormatter::withNoun(count($rounds->titleIds()), 'title', 'titles'),
            CountFormatter::format(count($rounds->due([]))),
        ), LogChannel::SCAN_ENRICH_LANE);

        return true;
    }

    /**
     * The passes, rounds, and inbox that a lane which ended saved, opened again on the connections
     * usable now. It is null when the state is missing or damaged, or names a connection that is
     * no longer usable, and the caller treats that as a lost row.
     *
     * @param list<Connection> $connections
     * @return array{passes: non-empty-list<MetadataProviderSyncContext>, rounds: MetadataProviderLaneRounds, inbox: LaneInbox}|null
     */
    private function resume(LaneScope $scope, array $connections, LaneAbortWatch $abort): ?array
    {
        if ($scope->stateKey === '') {
            return null;
        }
        $loaded = $this->states->load($scope->stateKey, $scope->lane->value)->log($this->resultHandler, __METHOD__);
        $state = $loaded->isSuccess() ? $loaded->getValue() : [];
        $savedRounds = $state['rounds'] ?? null;
        $savedPasses = $state['passes'] ?? null;
        if (!is_array($savedRounds) || !is_array($savedPasses) || $savedPasses === []) {
            return null;
        }
        $byId = [];
        foreach ($connections as $connection) {
            $byId[$connection->id] = $connection;
        }
        $passes = [];
        foreach ($savedPasses as $saved) {
            $connection = is_array($saved) ? ($byId[Cast::toString($saved['connection'] ?? '')] ?? null) : null;
            if (!is_array($saved) || $connection === null) {
                return null;
            }
            $opened = $this->sync->resumeRounds($connection, $saved);
            if (!$opened instanceof MetadataProviderSyncContext) {
                $opened->log($this->resultHandler, __METHOD__);

                return null;
            }
            $opened->pass->stopWhen($abort->aborted(...));
            $passes[] = $opened;
        }

        return [
            'passes' => $passes,
            'rounds' => MetadataProviderLaneRounds::fromSaved($savedRounds),
            'inbox' => new LaneInbox($scope->inboxFile, Cast::toInt($state['inbox'] ?? 0)),
        ];
    }

    /**
     * Works one round over the given titles on every connection, and notes what each left. The
     * round reports its progress as the pass's: the titles it does not work count as done.
     *
     * @param list<MetadataProviderSyncContext> $passes
     * @param list<int> $titleIds
     */
    private function round(array $passes, MetadataProviderLaneRounds $rounds, array $titleIds, bool $sourcesAnswered, bool $withOwed, bool $forceFetch, LaneAbortWatch $abort, LaneProgressWriter $writer): void
    {
        $digests = $titleIds === [] ? [] : $this->sync->anchorDigests($passes[0], $titleIds);
        $all = count($rounds->titleIds());
        $left = [];
        foreach ($passes as $pass) {
            if ($pass->pass->isOver()) {
                continue;
            }
            $writer->countFrom($all - count($titleIds), $all);
            // A forced pass forces each title until a round settles it, so a title a round held
            // is still forced, and one a source moved after its fetch is not fetched twice for it.
            $force = [];
            foreach ($titleIds as $titleId) {
                $force[$titleId] = $forceFetch && $rounds->isOpen($titleId);
            }
            foreach ($this->sync->workRound($pass, $force, $sourcesAnswered, $withOwed, $abort) as $titleId) {
                $left[$titleId] = true;
            }
        }
        $rounds->worked($titleIds, $digests, array_keys($left));
        $writer->countFrom(0, 0);
        $abort->advance($all - count($left), $all);
    }

    /**
     * Gives the memory a round used back to the system, and logs how much went back. It runs
     * once when the lane starts to wait and not on each poll of its inbox, because a release
     * also empties SQLite's page cache, which the next round fills again.
     */
    private function giveBackMemory(): void
    {
        $reclaimed = $this->memoryReclaimer->reclaim();
        if ($reclaimed->wasMeasured()) {
            $this->logger->verbose(sprintf(
                'Gave back %d MB while waiting for the next round, from %d MB to %d MB.',
                intdiv($reclaimed->freedBytes(), 1_048_576),
                intdiv((int) $reclaimed->beforeBytes, 1_048_576),
                intdiv((int) $reclaimed->afterBytes, 1_048_576),
            ), LogChannel::SCAN_ENRICH_LANE);
        }
    }

    /**
     * Adds the titles the scan found after the lane started, and owes each connection their fetch.
     *
     * @param list<MetadataProviderSyncContext> $passes
     * @param list<string> $titlePaths
     */
    private function addTitles(array $passes, MetadataProviderLaneRounds $rounds, array $titlePaths): void
    {
        $added = $rounds->add($this->phases->titleIdsAt($titlePaths));
        if ($added === []) {
            return;
        }
        foreach ($passes as $pass) {
            $this->sync->oweFound($pass, $added);
        }
    }

    /**
     * Ends every connection's pass and hands its titles to the parent's final merge.
     *
     * @param list<MetadataProviderSyncContext> $passes
     * @return array<string, int>
     */
    private function close(array $passes, LaneProgressWriter $writer, LaneAbortWatch $abort, bool $forceFetch, DeferredMerge $deferredMerge, ChangedRows $changedRows): array
    {
        $counts = ['titles' => 0, 'fetched' => 0, 'unchanged' => 0, 'failed' => 0, 'changed' => 0, 'requests' => 0, 'withoutId' => 0, 'refused' => 0, 'refetched' => 0, 'reanchored' => 0, 'endedBy' => 0];
        foreach ($passes as $pass) {
            if ($abort->aborted()) {
                $pass->pass->stop();
            }
            $closed = $this->sync->closeRounds($pass, $forceFetch)->log($this->resultHandler, __METHOD__);
            if ($closed->isFailure()) {
                continue;
            }
            $stats = $closed->getValue();
            $deferredMerge->owe($stats->writtenTitleIds());
            $deferredMerge->owe($stats->failedTitleIds());
            $changedRows->titles($stats->changedTitleIds());
            $counts['titles'] += $stats->titles;
            $counts['fetched'] += $stats->fetched;
            $counts['unchanged'] += $stats->unchanged;
            $counts['failed'] += $stats->failed;
            $counts['changed'] += $stats->changed();
            $counts['requests'] += $stats->requests;
            $counts['withoutId'] += $stats->withoutId;
            $counts['refused'] += $stats->refused;
            $counts['refetched'] += $stats->refetched;
            $counts['reanchored'] += $stats->reanchored;
            // Why the first pass that stopped early stopped, which the closing line of a recheck names.
            $counts['endedBy'] = $counts['endedBy'] ?: EnrichmentOutcome::endedByCount($stats->endedBy);
            $this->logger->verbose($stats->summary($pass->connection->name), LogChannel::SCAN_ENRICH_LANE);
        }
        $writer->endPhase($abort->aborted() ? 'stopped' : '');

        return $counts;
    }
}
