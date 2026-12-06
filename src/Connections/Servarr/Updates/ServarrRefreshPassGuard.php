<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\ServarrCommandClient;
use App\Connections\Servarr\Clients\ServarrCommandWaiter;
use App\Connections\Servarr\Models\ServarrCommand;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\TitleMoveWatch;
use Closure;

/**
 * Keeps a title folder move from losing Sonarr's or Radarr's file records to a scheduled
 * refresh pass.
 *
 * A scheduled RefreshSeries or RefreshMovie loads every title when it starts and rescans a
 * title not due an info refresh from that copy. A title moved during the pass is rescanned at
 * its old folder, and every file record is dropped as missing from disk. {@see waitBeforeMove()}
 * waits while such a pass runs on a connection that tracks a moving title, and
 * {@see repairAfterMove()} rescans each moved title once a pass that began during the move ends.
 */
class ServarrRefreshPassGuard
{
    /** @var Closure(): float */
    private readonly Closure $now;

    /** @param (Closure(): float)|null $now Monotonic seconds, a seam for tests. */
    public function __construct(
        private readonly LoggerInterface                 $logger,
        private readonly ResultHandler                   $resultHandler,
        private readonly ServarrContextProcessor         $contexts,
        private readonly MediaManagerSatelliteRepository $titles,
        private readonly ServarrCommandClient            $commands,
        private readonly ServarrCommandWaiter            $waiter,
        private readonly ServarrProcessor                $processor,
        ?Closure                                         $now = null,
    ) {
        $this->now = $now ?? static fn(): float => hrtime(true) / 1_000_000_000;
    }

    /**
     * Waits until no scheduled refresh pass runs on any Sonarr or Radarr connection that
     * tracks one of `$titlePaths`, and returns the newest command id each connection listed
     * then. A pass still running when the wait gives up counts as one that began after it.
     *
     * @param list<string> $titlePaths The title folders about to move.
     */
    public function waitBeforeMove(array $titlePaths): TitleMoveWatch
    {
        $since = [];
        foreach ($this->trackingContexts($titlePaths) as $connectionId => $context) {
            $since[$connectionId] = $this->waitForPasses($context);
        }

        return new TitleMoveWatch($since);
    }

    /**
     * Sends one rescan of each moved title whose connection began a scheduled refresh pass
     * during the move, after that pass ends. The rescan the move sent itself can run before
     * the pass reaches the title, and the pass then drops every file record.
     *
     * @param list<string> $movedTitlePaths The new folders whose Sonarr or Radarr path was updated.
     */
    public function repairAfterMove(TitleMoveWatch $watch, array $movedTitlePaths): void
    {
        /** @var array<int, array{context: ServarrContext, paths: list<string>}> $byConnection */
        $byConnection = [];
        foreach ($movedTitlePaths as $path) {
            $context = $this->contexts->create($path);
            $connectionId = $context?->getDbId();
            if ($context === null || $connectionId === null || $watch->sinceCommandId($connectionId) === null) {
                continue;
            }
            $byConnection[$connectionId] ??= ['context' => $context, 'paths' => []];
            $byConnection[$connectionId]['paths'][] = $path;
        }

        foreach ($byConnection as $connectionId => ['context' => $context, 'paths' => $paths]) {
            $read = $this->commands->scheduledRefreshes($context)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                $passName = $context->getMeta()->refreshCommand;
                $this->logger->warning(sprintf(
                    'Could not read whether %s began a scheduled %s during the move, so %s %s not rescanned after it.',
                    LogText::name($context->getConnectionName()),
                    LogText::name($passName),
                    CountFormatter::withNoun(count($paths), 'moved title', 'moved titles'),
                    count($paths) === 1 ? 'is' : 'are',
                ), LogCategory::forClass(self::class));
                continue;
            }
            $passes = $read->getValue()->after((int) $watch->sinceCommandId($connectionId));
            if ($passes === []) {
                continue;
            }

            $deadline = ($this->now)() + SettingsRegistry::SERVARR_REFRESH_PASS_REPAIR_WAIT_SECONDS;
            $unended = null;
            foreach ($passes as $pass) {
                if ($pass->status->isFinished()) {
                    continue;
                }
                $this->logger->info(sprintf(
                    'Waiting for %s to finish scheduled %s command %d, which began during the move, before rescanning %s.',
                    LogText::name($context->getConnectionName()),
                    LogText::name($pass->name),
                    $pass->id,
                    CountFormatter::withNoun(count($paths), 'moved title', 'moved titles'),
                ), LogCategory::forClass(self::class));
                $waited = $this->waiter->wait($context, $pass, max(1, (int) ceil($deadline - ($this->now)())))
                    ->withLogLevel(LogLevel::Notice)->log($this->resultHandler, __METHOD__);
                if ($waited->isRuntimeFailure()) {
                    $unended ??= $pass;
                }
            }

            foreach ($paths as $path) {
                if (!$this->processor->rescan($path)) {
                    continue;
                }
                if ($unended === null) {
                    $this->logger->info(sprintf(
                        'Rescanned %s in %s after a scheduled %s that began during the move.',
                        LogText::path($path),
                        LogText::name($context->getConnectionName()),
                        LogText::name($passes[0]->name),
                    ), LogCategory::forClass(self::class));
                    continue;
                }
                // A rescan that runs before the pass reaches the title loses to it.
                $this->logger->warning(sprintf(
                    '%s was rescanned while %s still ran scheduled %s command %d, so it can still lose its file records. Rescan it in %s once that command ends.',
                    LogText::path($path),
                    LogText::name($context->getConnectionName()),
                    LogText::name($unended->name),
                    $unended->id,
                    LogText::name($context->getConnectionName()),
                ), LogCategory::forClass(self::class));
            }
        }
    }

    /**
     * Waits while a scheduled pass runs on one connection and returns the command id a pass
     * must exceed to count as one that began during the move.
     */
    private function waitForPasses(ServarrContext $context): int
    {
        $deadline = ($this->now)() + SettingsRegistry::SERVARR_REFRESH_PASS_WAIT_SECONDS;
        /** @var array<int, true> $announced */
        $announced = [];
        while (true) {
            $read = $this->commands->scheduledRefreshes($context)->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                // Every scheduled pass listed after the move then counts as one it overlapped.
                return 0;
            }
            $refreshes = $read->getValue();
            $running = $refreshes->unfinished();
            if ($running === []) {
                return $refreshes->newestCommandId;
            }

            $first = $running[0];
            $remaining = (int) ceil($deadline - ($this->now)());
            if ($remaining > 0) {
                if (!isset($announced[$first->id])) {
                    $announced[$first->id] = true;
                    $this->logger->info(sprintf(
                        'Waiting for %s to finish scheduled %s command %d before moving, because a title moved during it loses its file records.',
                        LogText::name($context->getConnectionName()),
                        LogText::name($first->name),
                        $first->id,
                    ), LogCategory::forClass(self::class));
                }
                // Giving up here costs a rescan after the pass, not the files, so it is a notice.
                $waited = $this->waiter->wait($context, $first, $remaining)
                    ->withLogLevel(LogLevel::Notice)->log($this->resultHandler, __METHOD__);
                if (!$waited->isRuntimeFailure()) {
                    continue;
                }
            }

            $this->logger->info(sprintf(
                '%s is still running scheduled %s command %d, so the move goes ahead and each moved title is rescanned once the pass ends.',
                LogText::name($context->getConnectionName()),
                LogText::name($first->name),
                $first->id,
            ), LogCategory::forClass(self::class));

            return min(array_map(static fn(ServarrCommand $pass): int => $pass->id, $running)) - 1;
        }
    }

    /**
     * The Sonarr and Radarr connections, by id, that track one of the title folders and take
     * change notifications. Lidarr keeps no title folder path, so it is left out.
     *
     * @param list<string> $titlePaths
     * @return array<int, ServarrContext>
     */
    private function trackingContexts(array $titlePaths): array
    {
        $contexts = [];
        foreach ($titlePaths as $path) {
            $context = $this->contexts->create($path);
            $connectionId = $context?->getDbId();
            if ($context === null || $connectionId === null || isset($contexts[$connectionId])
                || $context->isLidarr() || !$context->notifiesOnChanges()) {
                continue;
            }
            $title = $this->titles->findTitleByPath($path, $connectionId)->log($this->resultHandler, __METHOD__);
            if ($title->isFailure() || ($title->getValue()['servarr_title_id'] ?? 0) < 1) {
                continue;
            }
            $contexts[$connectionId] = $context;
        }

        return $contexts;
    }
}
