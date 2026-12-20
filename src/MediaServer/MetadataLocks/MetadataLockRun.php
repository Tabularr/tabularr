<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionsNotRead;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\OnlyConnectionOutages;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\MediaServer\SeriesWriters\SeriesWriters;

/**
 * Locks or unlocks one series or movie after another on every server that holds it. One run uses one
 * of these.
 *
 * A permission taken away, a connection changed, or one turned off while it runs ends the run: every
 * series or movie after that is refused before its server is asked anything.
 */
class MetadataLockRun
{
    private string $ended = '';

    /** How many series or movies in a row failed. */
    private int $failed = 0;

    public function __construct(
        private readonly LockServers $servers,
        private readonly LockTargetRepository $targets,
        private readonly LockPlanner $lockPlanner,
        private readonly UnlockPlanner $unlockPlanner,
        private readonly LockWriter $writer,
        private readonly FieldLockRepository $records,
        private readonly ResultHandler $resultHandler,
        private readonly SeriesWriters $writers,
    ) {}

    /** The servers the run could not read, which the task's message leads with, null where no monitor is asked. */
    public function notRead(): ?ConnectionsNotRead
    {
        return $this->servers->notRead();
    }

    /** The run's problem when it is only servers it could not read, as {@see LockServers::onlyOutages()} answers it. */
    public function onlyOutages(): ?OnlyConnectionOutages
    {
        return $this->servers->onlyOutages();
    }

    /** Why the run ended early, '' while it goes on. */
    public function ended(): string
    {
        return $this->ended;
    }

    /**
     * @param list<string> $paths The chosen files of one series or movie.
     * @param array<string, string>|null $preview What the dry run this run carries out showed, null for none.
     */
    public function lock(string $titlePath, array $paths, LockOptions $options, ?array $preview): LockResult
    {
        if ($options->dryRun) {
            return $this->counted($this->lockSeries($paths, $options, $preview));
        }
        // In the middle of a change of numbers half of the episodes show the text of before.
        $claim = $this->writers->claim(SeriesWriters::LOCK_METADATA, [$titlePath])->log($this->resultHandler, __METHOD__);
        if ($claim->isFailure()) {
            return $claim->isRuntimeFailure() ? LockResult::refused(LockRefusal::Busy, [ReaderMessage::of($claim)]) : $this->counted(LockResult::failed($claim));
        }
        try {
            return $this->counted($this->lockSeries($paths, $options, $preview));
        } finally {
            $claim->getValue()->release();
        }
    }

    /** @param list<string> $paths The chosen files of one series or movie. */
    public function unlock(string $titlePath, array $paths, UnlockOptions $options): LockResult
    {
        return $this->counted($this->unlockSeries($titlePath, $paths, $options));
    }

    /** Several series or movies in a row that fail end the run, so a server that is down is not asked once for each. */
    private function counted(LockResult $result): LockResult
    {
        $this->failed = $result->kind === LockResultKind::Failed ? $this->failed + 1 : 0;
        if ($this->ended === '' && $this->failed >= SettingsRegistry::METADATA_LOCK_FAILED_SERIES_MAX) {
            $this->ended = ($result->failure?->getMessage() ?? '') . ' ' . CountFormatter::withNoun($this->failed, 'series or movie', 'series or movies') . ' in a row failed.';
        }

        return $result;
    }

    /**
     * @param list<string> $paths
     * @param array<string, string>|null $preview
     */
    private function lockSeries(array $paths, LockOptions $options, ?array $preview): LockResult
    {
        $found = $this->found($paths);
        if ($found->isFailure()) {
            return self::notAsked($found) ?? LockResult::failed($found);
        }
        ['servers' => $servers, 'targets' => $targets] = $found->getValue();
        if ($servers === []) {
            return LockResult::refused(LockRefusal::NotThere);
        }
        $counts = [];
        $items = [];
        $details = [];
        $episodes = [];
        $seen = [];
        $left = 0;
        $already = 0;
        $blocked = '';
        $anotherWork = false;
        foreach ($servers as $server) {
            $planned = $this->lockPlanner->plan($server, $targets[$server->connection->id], $options, $preview)->log($this->resultHandler, __METHOD__);
            if ($planned->isFailure()) {
                return self::unfinished($counts, $items, $planned);
            }
            $plan = $planned->getValue();
            $already += array_sum($plan->already);
            $anotherWork = $anotherWork || $plan->anotherWork;
            $says = LockText::left($plan, $server->connection->type);
            foreach (['Shown as another episode' => $plan->another, 'No match' => $plan->unmatched] as $label => $of) {
                if ($of !== []) {
                    $episodes[$label] = [...$episodes[$label] ?? [], ...$of];
                }
            }
            if ($plan->locks !== [] && !LockServers::allowed($server)) {
                $says[] = ConnectionChange::MetadataLocks->isOffIn($server->connection);
                if (!$options->dryRun) {
                    $blocked = $server->connection->name;
                    array_push($details, ...self::named($server, $says, $servers));
                    continue;
                }
            }
            if ($options->dryRun) {
                $done = $plan->counts();
                foreach ($plan->locks as $lock) {
                    $seen[LockPlanner::key($server, $lock->item)] = $lock->item->signature();
                    $items[LockPlanner::key($server, $lock->item)] = $lock->item->kind->value;
                }
            } else {
                $write = $this->writer->lock($server, $plan->locks, $options->jobId);
                $items += self::keyed($server, $write->items);
                if ($write->failure !== null) {
                    return self::unfinished(self::add($counts, $write->done), $items, $write->failure);
                }
                $done = $write->done;
                if ($write->withdrawn !== '') {
                    $this->ended = $write->withdrawn;
                }
                if ($write->changed > 0) {
                    $says[] = CountFormatter::withNoun($write->changed, 'text changed in ' . self::app($server) . ' as it was locked, and is locked as it shows now.', 'texts changed in ' . self::app($server) . ' as they were locked, and are locked as they show now.');
                }
                if ($write->left > 0) {
                    $left += $write->left;
                    $says[] = CountFormatter::withNoun($write->left, 'field was not locked.', 'fields were not locked.');
                }
            }
            $counts = self::add($counts, $done);
            array_push($details, ...self::named($server, [...$says, ...$this->otherLibraries($server, $plan)], $servers));
        }
        if ($this->ended !== '' && array_sum($counts) === 0) {
            return LockResult::failed(Result::dependencyFailure('The run ended early. ' . $this->ended, LogLevel::Warning));
        }
        if (array_sum($counts) > 0) {
            $ended = $this->ended === '' ? [] : ['The run ended early. ' . $this->ended];

            return new LockResult(
                $options->dryRun ? LockResultKind::Would : LockResultKind::Done,
                LockText::summary(array_count_values($items), $counts, 'locked', $options->dryRun),
                [...$details, ...$ended],
                $episodes,
                $seen,
                fields: LockText::of(array_count_values($items), $counts),
            );
        }
        $refusal = match (true) {
            $blocked !== ''                     => LockRefusal::NotAllowed,
            $left > 0                           => LockRefusal::NothingToLock,
            $already > 0                        => LockRefusal::LockedAlready,
            $anotherWork && $episodes === []    => LockRefusal::AnotherWork,
            default                             => LockRefusal::NothingToLock,
        };

        return new LockResult(LockResultKind::Refused, details: $details, episodes: $episodes, refusal: $refusal, server: $blocked);
    }

    /** @param list<string> $paths */
    private function unlockSeries(string $titlePath, array $paths, UnlockOptions $options): LockResult
    {
        $found = $this->found($options->undoOf === null ? $paths : []);
        $shows = $found->isFailure() ? $found : $this->targets->showsOfTitle($titlePath, $this->servers->types())->log($this->resultHandler, __METHOD__);
        if ($shows->isFailure()) {
            return self::notAsked($shows) ?? LockResult::failed($shows);
        }
        ['servers' => $servers, 'targets' => $targets] = $found->getValue();
        $showIds = [];
        foreach ($shows->getValue() as $show) {
            $opened = $this->open($show['connectionKey'], $show['connectionId']);
            if ($opened->isFailure()) {
                return LockResult::failed($opened);
            }
            if ($opened->getValue() !== null) {
                $servers[$show['connectionKey']] = $opened->getValue();
                $showIds[$show['connectionKey']][] = $show['showId'];
            }
        }
        if ($servers === []) {
            return LockResult::refused(LockRefusal::NotThere);
        }
        $counts = [];
        $items = [];
        $details = [];
        $blocked = '';
        $left = 0;
        $elsewhere = false;
        foreach ($servers as $key => $server) {
            $planned = $this->unlockPlanner->plan($server, $showIds[$key] ?? [], $targets[$key] ?? [], $options)->log($this->resultHandler, __METHOD__);
            if ($planned->isFailure()) {
                return self::unfinished($counts, $items, $planned);
            }
            $plan = $planned->getValue();
            $elsewhere = $elsewhere || $plan->elsewhere > 0;
            $says = LockText::kept($plan, $server->connection->type);
            if ($plan->locks !== [] && !LockServers::allowed($server)) {
                $says[] = ConnectionChange::MetadataLocks->isOffIn($server->connection);
                if (!$options->dryRun) {
                    $blocked = $server->connection->name;
                    array_push($details, ...self::named($server, $says, $servers));
                    continue;
                }
            }
            if ($options->dryRun) {
                $done = $plan->counts();
                foreach ($plan->locks as $lock) {
                    $items[LockPlanner::key($server, $lock->item)] = $lock->item->kind->value;
                }
            } else {
                $forgotten = $this->records->forget($plan->stale)->log($this->resultHandler, __METHOD__);
                $write = $this->writer->unlock($server, $plan->locks, $plan->records);
                $items += self::keyed($server, $write->items);
                $failure = $write->failure ?? ($forgotten->isFailure() ? $forgotten : null);
                if ($failure !== null) {
                    return self::unfinished(self::add($counts, $write->done), $items, $failure);
                }
                $done = $write->done;
                if ($write->withdrawn !== '') {
                    $this->ended = $write->withdrawn;
                }
                if ($write->left > 0) {
                    $left += $write->left;
                    $says[] = CountFormatter::withNoun($write->left, 'field was not unlocked.', 'fields were not unlocked.');
                }
            }
            $counts = self::add($counts, $done);
            array_push($details, ...self::named($server, $says, $servers));
        }
        if ($this->ended !== '' && array_sum($counts) === 0) {
            return LockResult::failed(Result::dependencyFailure('The run ended early. ' . $this->ended, LogLevel::Warning));
        }
        if (array_sum($counts) > 0) {
            return new LockResult(
                $options->dryRun ? LockResultKind::Would : LockResultKind::Done,
                LockText::summary(array_count_values($items), $counts, 'unlocked', $options->dryRun),
                [...$details, self::untilRefresh($servers), ...($this->ended === '' ? [] : ['The run ended early. ' . $this->ended])],
                fields: LockText::of(array_count_values($items), $counts),
            );
        }

        $refusal = match (true) {
            $blocked !== '' => LockRefusal::NotAllowed,
            $left > 0       => LockRefusal::NotThere,
            $elsewhere      => LockRefusal::AnotherServer,
            default         => LockRefusal::NothingToUnlock,
        };

        return LockResult::refused($refusal, $details, $blocked);
    }

    /**
     * The open servers of these files, and what each holds of them.
     *
     * @param list<string> $paths
     * @return Result<array{servers: array<string, LockServer>, targets: array<string, list<LockTarget>>}>
     */
    private function found(array $paths): Result
    {
        $read = $this->targets->ofFiles($paths, $this->servers->types())->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $servers = [];
        $targets = [];
        foreach ($read->getValue() as $target) {
            $opened = $this->open($target->connectionKey, $target->connectionId);
            if ($opened->isFailure()) {
                // A server the run asks nothing more leaves the series as it was, which is no
                // failure of the series, and the run's message names the server once.
                return $opened->getFailureReason() === LockRefusal::NotAsked
                    ? $opened->withCause(Result::dependencyFailure($this->servers->nameOf($target->connectionKey), LogLevel::Debug))
                    : $opened;
            }
            if ($opened->getValue() !== null) {
                $servers[$target->connectionKey] = $opened->getValue();
                $targets[$target->connectionKey][] = $target;
            }
        }

        return Result::successWithArray(['servers' => $servers, 'targets' => $targets], '', LogLevel::Debug);
    }

    /**
     * The series left as it was because a server that holds it is asked nothing more in the run,
     * with the sentence that says why and the server's name, which {@see found()} carries as the
     * failure's cause, or null for any other failure.
     *
     * @param Result<mixed> $failure
     */
    private static function notAsked(Result $failure): ?LockResult
    {
        if ($failure->getFailureReason() !== LockRefusal::NotAsked) {
            return null;
        }

        return LockResult::refused(LockRefusal::NotAsked, [$failure->getMessage()], $failure->getCause()?->getMessage() ?? '');
    }

    /** @return Result<LockServer|null> */
    private function open(string $key, int $connectionId): Result
    {
        return $this->servers->open($key, $connectionId)->log($this->resultHandler, __METHOD__);
    }

    /**
     * What was done before the series or movie ended, on this server and the ones before it, is told
     * with why it ended.
     *
     * @param array<string, int> $counts by field
     * @param array<string, string> $items the kind of each item, by its server and id
     * @param Result<mixed> $why
     */
    private static function unfinished(array $counts, array $items, Result $why): LockResult
    {
        $done = LockText::of(array_count_values($items), $counts);

        return LockResult::failed($done === '' ? $why : Result::dependencyFailure($why->getMessage() . ' Done before that: ' . $done . '.', LogLevel::Warning)->withCause($why));
    }

    /**
     * The kind of each item a server wrote, by the server and the item's id, so that items of two
     * servers with the same id are counted apart.
     *
     * @param array<string, string> $items by id
     * @return array<string, string>
     */
    private static function keyed(LockServer $server, array $items): array
    {
        $keyed = [];
        foreach ($items as $remoteId => $kind) {
            $keyed[$server->connection->id . ':' . $server->id . ':' . $remoteId] = $kind;
        }

        return $keyed;
    }

    /** @return list<string> */
    private function otherLibraries(LockServer $server, LockPlan $plan): array
    {
        if ($plan->locks === [] || $plan->showIds === []) {
            return [];
        }
        $others = $this->targets->otherLibraries($server->connectionId, $plan->showIds)->log($this->resultHandler, __METHOD__);

        $movie = array_any($plan->locks, static fn(PlannedLock $lock): bool => $lock->item->kind === LockItemKind::Movie);

        return $others->isFailure() || $others->getValue() === [] ? [] : [self::app($server) . ' also has the ' . ($movie ? 'movie' : 'series') . ' in ' . ListWords::joined($others->getValue()) . ', where its locks are its own.'];
    }

    /** The server's product name, such as Plex. */
    private static function app(LockServer $server): string
    {
        return ConnectionTypeCatalog::label($server->connection->type);
    }

    /**
     * Until when an unlocked text stays, which names the servers.
     *
     * @param array<string, LockServer> $servers
     */
    private static function untilRefresh(array $servers): string
    {
        $apps = array_values(array_unique(array_map(self::app(...), array_values($servers))));

        return count($apps) === 1 ? 'The text stays until ' . $apps[0] . '\'s next refresh.' : 'The text stays until the next refresh of ' . ListWords::joined($apps) . '.';
    }

    /**
     * Sentences that name their server where there are several.
     *
     * @param list<string> $lines
     * @param array<string, LockServer> $servers
     * @return list<string>
     */
    private static function named(LockServer $server, array $lines, array $servers): array
    {
        return count($servers) === 1 ? $lines : array_map(static fn(string $line): string => $server->connection->name . ': ' . $line, $lines);
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, int> $more
     * @return array<string, int>
     */
    private static function add(array $counts, array $more): array
    {
        foreach ($more as $field => $count) {
            $counts[$field] = ($counts[$field] ?? 0) + $count;
        }

        return $counts;
    }
}
