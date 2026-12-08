<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Remote\TitleTagRemoteRefresher;

/**
 * The per-connection half of a reconcile: read each connection's tags, sync the new ones, and
 * record the run.
 *
 * Every enabled connection whose tags Tabularr syncs, Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby, is read
 * whatever its mode, so its sync settings name its tags before its sync is turned on, and the roles
 * and rules that the Edit Title Tags warnings read stay current. Each read is one request for the
 * whole app, because a Plex read is its label catalog alone, and the Plex sync reads which titles
 * carry each label. A connection that is on then applies its plan, which creates links and pulls
 * their assignments, and one that is off applies none. A connection that cannot be read, or whose
 * plan fails, stops alone with its reason recorded, and the others go on.
 */
final class TagSyncRunner
{
    public function __construct(
        private readonly TagSyncSettingsService $settingsService,
        private readonly TitleTagRemoteRefresher $refresher,
        private readonly TagSyncEngine $engine,
        private readonly TagSyncScheduleStore $schedules,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Syncs every connection in `$connectionIds`, or every connection a reconcile covers when it
     * is null. A dry run reads the apps and plans, and writes no tag or link. It records the run of
     * an off connection only, because an off connection's run is the read alone, so its dry run
     * did all of it, and the tag sync dialog then knows the app was read even when it holds no tag.
     *
     * @param list<int>|null $connectionIds
     * @return Result<list<TagSyncConnectionOutcome>>
     */
    public function run(?array $connectionIds, bool $dryRun): Result
    {
        $targets = $this->targets($connectionIds);
        if ($targets->isFailure()) {
            return $targets;
        }

        $outcomes = [];
        foreach ($targets->getValue() as $connection) {
            $outcome = $this->syncOne($connection, $dryRun);
            if (!$dryRun || $connection->settings->mode === TagSyncMode::Off) {
                $this->settingsService->recordRun($connection->connectionId, $outcome->error)
                    ->log($this->resultHandler, __METHOD__);
            }
            if (!$dryRun) {
                $this->keepSchedule($connection);
            }
            $outcomes[] = $outcome;
        }

        return Result::successWithArray($outcomes, sprintf('Synced the tags of %s connection(s).', CountFormatter::format(count($outcomes))), LogLevel::Debug);
    }

    /**
     * The connections to sync, in catalog order and narrowed to `$connectionIds`: every enabled
     * connection whose tags Tabularr syncs.
     *
     * @param list<int>|null $connectionIds
     * @return Result<list<TagSyncConnection>>
     */
    private function targets(?array $connectionIds): Result
    {
        $connections = $this->settingsService->connections();
        if ($connections->isFailure()) {
            return $connections;
        }

        $targets = [];
        foreach ($connections->getValue() as $connection) {
            if ($connectionIds === null || in_array($connection->connectionId, $connectionIds, true)) {
                $targets[] = $connection;
            }
        }

        return Result::successWithArray($targets, sprintf('%s connection(s) to sync.', CountFormatter::format(count($targets))), LogLevel::Debug);
    }

    private function syncOne(TagSyncConnection $connection, bool $dryRun): TagSyncConnectionOutcome
    {
        $id = $connection->connectionId;
        $refreshed = $this->refresher->refreshConnection($id)->log($this->resultHandler, __METHOD__);
        if ($refreshed->isFailure()) {
            return new TagSyncConnectionOutcome($id, $connection->name, null, 0, ReaderMessage::of($refreshed));
        }
        if ($connection->settings->mode === TagSyncMode::Off) {
            return new TagSyncConnectionOutcome($id, $connection->name, null, 0, null);
        }

        if ($dryRun) {
            $planned = $this->engine->preview($id)->log($this->resultHandler, __METHOD__);
            if ($planned->isFailure()) {
                return new TagSyncConnectionOutcome($id, $connection->name, null, 0, ReaderMessage::of($planned));
            }

            return new TagSyncConnectionOutcome($id, $connection->name, $planned->getValue()->counts(), 0, null);
        }

        $applied = $this->engine->apply($id)->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return new TagSyncConnectionOutcome($id, $connection->name, null, 0, ReaderMessage::of($applied));
        }
        $value = $applied->getValue();

        return new TagSyncConnectionOutcome($id, $connection->name, $value->plan->counts(), $value->added, null);
    }

    /**
     * Keeps an own schedule's row named after its connection, which a rename of the
     * connection leaves behind, and puts back a row something deleted.
     */
    private function keepSchedule(TagSyncConnection $connection): void
    {
        if ($connection->settings->schedule !== TagSyncSchedule::Own) {
            return;
        }
        $this->schedules->keep($connection->connectionId, $connection->name, $connection->settings->intervalMinutes)
            ->log($this->resultHandler, __METHOD__);
    }
}
